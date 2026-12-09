<?php

declare(strict_types=1);

namespace OCA\AsyncAssembly;

use OCP\Config\IUserConfig;
use OCP\ITempManager;

/**
 * Assembly jobs, one per user and upload id, stored as lazy user config values in the database.
 * The database survives Redis restarts, cache evictions and the cache prefix change that comes with
 * every app or server update, so a poll never loses a job that is still running.
 *
 * Each chunked upload also has a lock file, flocked until the request ends: exclusively by a final
 * MOVE (and so by the assembling worker), shared by chunk PUT/DELETE and polls. The kernel drops the
 * lock when the worker dies, even on SIGKILL or reboot, so a job that says "started" while nobody
 * holds the lock exclusively was interrupted. The worker records its result before it lets go.
 */
class JobStore {
	private const APP = 'asyncassembly';
	private const KEEP = 7 * 24 * 3600;
	public const INTERRUPTED = ['status' => 'error', 'errorCode' => 500, 'errorMessage' => 'The upload assembly was interrupted'];

	public function __construct(
		private IUserConfig $config,
		private ITempManager $tempManager,
	) {
	}

	public static function isValidUploadId(string $uploadId): bool {
		return preg_match('/^[A-Za-z0-9._-]{1,48}$/', $uploadId) === 1;
	}

	public function get(string $uid, string $uploadId): ?array {
		if (!self::isValidUploadId($uploadId)) {
			return null;
		}
		// Always from the database: another request may have written it since this one first read user config.
		$this->config->clearCache($uid);
		$job = json_decode($this->config->getValueString($uid, self::APP, $this->key($uploadId), '', true), true);
		return is_array($job) ? $job : null;
	}

	public function put(string $uid, string $uploadId, array $job): void {
		$job['time'] ??= time();
		$this->config->setValueString($uid, self::APP, $this->key($uploadId), json_encode($job, JSON_THROW_ON_ERROR), true);
	}

	/** Only call while holding the upload's lock. */
	public function start(string $uid, string $uploadId, array $job): void {
		$this->prune($uid);
		$this->put($uid, $uploadId, ['status' => 'started', 'time' => time()] + $job);
	}

	/**
	 * Takes the upload's lock without waiting. PHP releases it when the request ends.
	 * Exclusive: final MOVEs (the assembly). Shared: chunk PUT/DELETE and polls, which may overlap each
	 * other (the client deletes stale chunks in parallel) but never an assembly.
	 *
	 * @return resource|false|null the held lock; false if another request holds it in a conflicting
	 *                             mode; null if there is no lock file (and $create is false) or it can't be created
	 */
	public function lock(string $uid, string $uploadId, bool $create, bool $exclusive = true) {
		$path = $this->lockPath($uid, $uploadId);
		if (!$create && !is_file($path)) {
			return null; // the common case for normal uploads; avoids a logged fopen warning in debug mode
		}
		$handle = @fopen($path, $create ? 'c' : 'r');
		if ($handle === false) {
			return null;
		}
		if (!flock($handle, ($exclusive ? LOCK_EX : LOCK_SH) | LOCK_NB)) {
			fclose($handle);
			return false;
		}
		return $handle;
	}

	private function prune(string $uid): void {
		foreach ($this->config->getKeys($uid, self::APP) as $key) {
			if (!str_starts_with($key, 'job_')) {
				continue;
			}
			$job = json_decode($this->config->getValueString($uid, self::APP, $key, '', true), true);
			if (!is_array($job) || time() - (int)($job['time'] ?? 0) > self::KEEP) {
				$this->config->deleteUserConfig($uid, self::APP, $key);
			}
		}
	}

	private function lockPath(string $uid, string $uploadId): string {
		// ponytail: lock files (empty, one per chunked upload) are never deleted by the app: deleting one a request
		// still has open would let the next request lock a new file at the same path. The OS's temp cleanup may
		// remove old ones, which is safe because Nextcloud deletes upload folders after 24 h.
		return rtrim($this->tempManager->getTempBaseDir(), '/') . '/asyncassembly-' . md5($uid . '/' . $uploadId) . '.lock';
	}

	private function key(string $uploadId): string {
		return 'job_' . $uploadId;
	}
}
