<?php

declare(strict_types=1);

namespace OCA\AsyncAssembly\Dav;

use OCA\AsyncAssembly\JobStore;
use OCA\DAV\Connector\Sabre\Exception\FileLocked;
use OCA\DAV\Connector\Sabre\File;
use OCA\DAV\Upload\FutureFile;
use OCP\IConfig;
use OCP\IRequest;
use OCP\ISession;
use OCP\IURLGenerator;
use OCP\IUserSession;
use Psr\Log\LoggerInterface;
use Sabre\DAV\Exception as DavException;
use Sabre\DAV\ICollection;
use Sabre\DAV\Server;
use Sabre\DAV\ServerPlugin;
use Sabre\HTTP\RequestInterface;

/**
 * Makes the final MOVE of a large chunked upload asynchronous for desktop clients.
 *
 * The client gets "202 Accepted" plus an OC-JobStatus-Location header right away and polls that URL
 * (desktop client: PropagateUploadFileNG::slotMoveJobFinished -> PollJob). After the response is sent,
 * this PHP-FPM worker runs the normal Nextcloud MOVE handlers (ChunkingV2Plugin, ChunkingPlugin) and
 * records the result.
 *
 * The worker holds the upload's lock (JobStore::lock) for the whole assembly. A repeated MOVE for the
 * same upload and destination gets the same poll URL; anything else that touches the upload's chunks
 * (another MOVE, a chunk PUT, a DELETE) gets 423 Locked, so the chunks can't change mid-assembly.
 */
class AsyncMovePlugin extends ServerPlugin {
	// ponytail: fixed 1 GiB threshold; at ~60 MB/s assembly, files up to ~5 GB still finish inside
	// Cloudflare's 100 s, so this leaves margin. Lower it if the disk gets slower.
	private const MIN_SIZE = 1024 ** 3;

	private Server $server;
	/** @var resource|null the upload lock this request holds until it ends */
	private $lock = null;
	/** Upload id this request claimed for asynchronous assembly. */
	private ?string $claimed = null;
	/** Source path this request is assembling right now; null outside an assembly. */
	private ?string $assembling = null;
	private bool $moved = false;

	public function __construct(
		private JobStore $jobs,
		private IRequest $request,
		private IUserSession $userSession,
		private ISession $session,
		private IURLGenerator $urlGenerator,
		private IConfig $config,
		private LoggerInterface $logger,
	) {
	}

	public function getPluginName(): string {
		return 'asyncassembly';
	}

	public function initialize(Server $server): void {
		$this->server = $server;
		// After authentication (beforeMethod:* at 10) and before Sabre's MOVE preconditions and quota,
		// so a repeated MOVE is answered the same way however the destination looks by now.
		$server->on('beforeMethod:MOVE', [$this, 'claim'], 20);
		// After QuotaPlugin (10), so quota errors still come back synchronously;
		// before ChunkingV2Plugin (90) and ChunkingPlugin (100), which do the actual assembly.
		$server->on('beforeMove', [$this, 'beforeMove'], 89);
		// Both chunking plugins emit afterMove right after publishing the file: our proof of completion.
		$server->on('afterMove', [$this, 'afterMove'], 1);
		// Before ChunkingV2Plugin's own handlers (100).
		$server->on('beforeMethod:DELETE', [$this, 'guardChunks'], 50);
		$server->on('beforeMethod:PUT', [$this, 'guardChunks'], 50);
	}

	/** Final MOVE of an upload: take the upload's lock, or answer a repeated MOVE. */
	public function claim(RequestInterface $request): bool {
		$uploadId = $this->uploadId($request->getPath(), true);
		if ($uploadId === null) {
			return true;
		}
		$uid = $this->userSession->getUser()->getUID();
		$eligible = $this->isLargeDesktopUpload();
		// Every final MOVE takes the lock, also the ones that stay synchronous, so none can overlap an assembly.
		$lock = $this->lockForMove($uid, $uploadId);
		if ($lock === null) {
			$this->logger->warning('Cannot create the upload lock file; assembling synchronously', ['app' => 'asyncassembly']);
			return true;
		}
		$job = $this->jobs->get($uid, $uploadId);
		if ($lock !== false) {
			$this->lock = $lock;
			$this->claimed = $eligible ? $uploadId : null;
			if (($job['status'] ?? '') === 'started') {
				// We hold the exclusive lock, so that assembly is no longer running. Record it, so
				// "started" in the database always means a live assembly.
				$this->jobs->put($uid, $uploadId, JobStore::INTERRUPTED);
			}
			return true; // beforeMove decides whether to go asynchronous
		}

		// An assembly holds the lock. If it's the same file (the client repeated the MOVE, e.g. the
		// first 202 got lost), hand out the same poll URL.
		if ($eligible
			&& ($job['status'] ?? '') === 'started'
			&& ($job['destination'] ?? null) === $this->destination($request)
			&& ($job['length'] ?? null) === $this->totalLength()) {
			$this->acceptAndDetach($uploadId);
			return false;
		}
		throw new FileLocked('This upload is being processed by another request');
	}

	/**
	 * @return resource|false|null the exclusive lock; false while an assembly holds it; null if the lock
	 *                             file can't be created
	 */
	private function lockForMove(string $uid, string $uploadId) {
		for ($try = 0; ; $try++) {
			$lock = $this->jobs->lock($uid, $uploadId, true);
			if ($lock !== false) {
				return $lock;
			}
			$shared = $this->jobs->lock($uid, $uploadId, false, false);
			if ($shared === false) {
				return false; // held exclusively: an assembly (or another final MOVE) is running
			}
			if (is_resource($shared)) {
				fclose($shared);
			}
			if ($try === 20) {
				throw new FileLocked('This upload is busy');
			}
			usleep(100_000); // only chunk requests or polls hold it, and they are short
		}
	}

	public function beforeMove(string $source, string $destination): bool {
		if ($this->assembling !== null) {
			return true; // our own re-emit below: let the stock handlers run
		}
		if ($this->claimed === null || $this->uploadId($source, true) !== $this->claimed) {
			return true;
		}
		$uid = $this->userSession->getUser()->getUID();
		$uploadId = $this->claimed;

		// Problems the stock handler reports instantly (missing chunks, sizes that don't add up,
		// destination is a folder) must stay synchronous: the client only resets a broken chunked
		// upload when it gets those errors on the MOVE itself, not through the poll.
		$sourceNode = $this->server->tree->getNodeForPath($source);
		if (!$sourceNode instanceof FutureFile
			|| (string)$sourceNode->getSize() !== $this->totalLength()
			|| ($this->server->tree->nodeExists($destination) && $this->server->tree->getNodeForPath($destination) instanceof ICollection)) {
			return true;
		}

		$this->jobs->start($uid, $uploadId, ['destination' => $destination, 'length' => $this->totalLength()]);
		$this->acceptAndDetach($uploadId);
		$this->assemble($uid, $uploadId, $source, $destination);
		return false;
	}

	public function afterMove(string $source, string $destination): void {
		if ($source === $this->assembling) {
			$this->moved = true;
		}
	}

	/**
	 * Chunk PUT or DELETE inside an upload folder: refused while the upload is being assembled. Otherwise
	 * the lock is held until this request ends, so no assembly can start underneath it.
	 */
	public function guardChunks(RequestInterface $request): bool {
		$uploadId = $this->uploadId($request->getPath(), false);
		if ($uploadId === null) {
			return true;
		}
		$lock = $this->jobs->lock($this->userSession->getUser()->getUID(), $uploadId, true, false);
		if ($lock === false) {
			throw new FileLocked('This upload is still being assembled');
		}
		$this->lock ??= $lock; // null: the lock file can't be created; stock behaviour
		return true;
	}

	private function assemble(string $uid, string $uploadId, string $source, string $destination): void {
		$this->assembling = $source;
		$this->moved = false;
		$error = null;
		// Nextcloud's File node calls header() while saving; the response is already sent, so that
		// would log a harmless "headers already sent" warning for every large upload. Drop just that one.
		$previous = set_error_handler(static function (int $no, string $msg, string $file = '', int $line = 0) use (&$previous): bool {
			if ($no === E_WARNING && str_starts_with($msg, 'Cannot modify header information')) {
				return true;
			}
			return $previous !== null && (bool)$previous($no, $msg, $file, $line);
		});
		try {
			$this->server->emit('beforeMove', [$source, $destination]);
		} catch (\Throwable $e) {
			$error = $e;
		} finally {
			restore_error_handler();
			$this->assembling = null;
		}

		try {
			$this->jobs->put($uid, $uploadId, $this->outcome($source, $destination, $error));
		} catch (\Throwable $e) {
			// The job stays "started"; once this request ends and drops the lock, polls report "interrupted".
			$this->logger->critical('Could not record async assembly result', ['app' => 'asyncassembly', 'exception' => $e]);
		}
	}

	private function outcome(string $source, string $destination, ?\Throwable $error): array {
		$context = ['app' => 'asyncassembly', 'source' => $source, 'destination' => $destination];
		if (!$this->moved) {
			$this->logger->error('Async chunk assembly failed', $context + ['exception' => $error ?? new \RuntimeException('No plugin completed the MOVE')]);
			return $this->failure($error);
		}
		if ($error !== null) {
			// The file was published; only a later afterMove listener failed.
			$this->logger->warning('Upload assembled, but a later listener failed', $context + ['exception' => $error]);
		}

		$this->server->tree->markDirty($destination); // don't read the ETag of the pre-MOVE node
		$node = $this->server->tree->getNodeForPath($destination);
		$expected = $this->totalLength();
		if (!$node instanceof File || (string)$node->getSize() !== $expected) {
			$size = $node instanceof File ? $node->getSize() : 'not a file';
			$this->logger->critical("Assembled upload has size $size instead of $expected", $context);
			return ['status' => 'error', 'errorCode' => 500, 'errorMessage' => 'The assembled file on the server has the wrong size'];
		}
		$fileId = $node->getFileId();
		$etag = $node->getETag();
		if ($fileId === null || $fileId === '' || trim((string)$etag, '"') === '') {
			$this->logger->error('Assembled upload has no file id or ETag', $context);
			return ['status' => 'error', 'errorCode' => 500, 'errorMessage' => 'The server could not assemble the upload'];
		}
		return ['status' => 'finished', 'fileId' => $fileId, 'ETag' => $etag];
	}

	private function failure(?\Throwable $error): array {
		if ($error instanceof DavException && $error->getHTTPCode() < 500) {
			return [
				'status' => 'error',
				'errorCode' => $error->getHTTPCode(),
				'errorMessage' => $error->getMessage() ?: 'The server could not assemble the upload',
			];
		}
		// Internal details (also 5xx messages Nextcloud wraps into Sabre exceptions) stay in the server log.
		return ['status' => 'error', 'errorCode' => 500, 'errorMessage' => 'The server could not assemble the upload'];
	}

	private function isLargeDesktopUpload(): bool {
		return function_exists('fastcgi_finish_request')
			// Object storage assembles through multipart uploads (ChunkingV2Plugin); not tested, so left stock.
			&& empty($this->config->getSystemValue('objectstore', null))
			&& empty($this->config->getSystemValue('objectstore_multibucket', null))
			&& $this->userSession->getUser() !== null
			&& $this->request->isUserAgent([IRequest::USER_AGENT_CLIENT_DESKTOP])
			&& (int)$this->totalLength() >= self::MIN_SIZE;
	}

	private function totalLength(): string {
		return (string)$this->server->httpRequest->getHeader('OC-Total-Length');
	}

	private function destination(RequestInterface $request): ?string {
		try {
			return $this->server->calculateUri((string)$request->getHeader('Destination'));
		} catch (\Throwable) {
			return null;
		}
	}

	/** Upload id of the current user's "uploads/<uid>/<id>/.file" (MOVE) or "uploads/<uid>/<id>[/...]" (PUT, DELETE). */
	private function uploadId(string $path, bool $finalFile): ?string {
		$pattern = $finalFile ? '#^uploads/([^/]+)/([^/]+)/\.file$#' : '#^uploads/([^/]+)/([^/]+)(?:/.*)?$#';
		if (preg_match($pattern, $path, $m) !== 1 || $m[1] !== $this->userSession->getUser()?->getUID()) {
			return null;
		}
		return JobStore::isValidUploadId($m[2]) ? $m[2] : null;
	}

	/** Send 202 + poll URL, end the HTTP request, and keep this worker running without Sabre answering again. */
	private function acceptAndDetach(string $uploadId): void {
		ignore_user_abort(true);
		if (function_exists('set_time_limit')) { // may be in disable_functions
			@set_time_limit(0);
		}
		$this->session->close(); // don't keep the PHP session locked while assembling

		http_response_code(202);
		header('OC-JobStatus-Location: ' . $this->urlGenerator->linkToRoute('asyncassembly.status.get', ['uploadId' => $uploadId]));
		header('Content-Length: 0');
		if (!fastcgi_finish_request()) {
			$this->logger->warning('fastcgi_finish_request() failed; the client waits for the whole assembly', ['app' => 'asyncassembly']);
		}

		// From here on Sabre must not write a response, not even for an exception.
		$this->server->httpResponse->setStatus(202);
		$this->server->sapi = new NullSapi();
	}
}
