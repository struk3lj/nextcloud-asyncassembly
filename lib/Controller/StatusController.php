<?php

declare(strict_types=1);

namespace OCA\AsyncAssembly\Controller;

use OCA\AsyncAssembly\JobStore;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;
use OCP\IUserSession;

/**
 * Poll endpoint in the format the desktop client's PollJob expects:
 * {"status": "started" | "finished" | "error", "fileId", "ETag", "errorCode", "errorMessage"}
 */
class StatusController extends Controller {
	private const PUBLIC_FIELDS = ['status', 'fileId', 'ETag', 'errorCode', 'errorMessage'];

	public function __construct(
		IRequest $request,
		private JobStore $jobs,
		private IUserSession $userSession,
	) {
		parent::__construct('asyncassembly', $request);
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	#[FrontpageRoute(verb: 'GET', url: '/status/{uploadId}')]
	public function get(string $uploadId): JSONResponse {
		$uid = $this->userSession->getUser()?->getUID();
		if ($uid === null || !JobStore::isValidUploadId($uploadId)) {
			return new JSONResponse(['status' => 'error', 'errorMessage' => 'Unknown upload job'], Http::STATUS_NOT_FOUND);
		}
		// Lock first, then the job: the worker writes its result before it releases the lock. If we get the
		// lock, we keep it while reading, so no new attempt can start in between.
		$probe = $this->jobs->lock($uid, $uploadId, false, false);
		$locked = $probe === false;
		$job = $this->jobs->get($uid, $uploadId);
		if (is_resource($probe)) {
			fclose($probe);
		}
		if ($job === null) {
			return new JSONResponse(['status' => 'error', 'errorMessage' => 'Unknown upload job'], Http::STATUS_NOT_FOUND);
		}
		if ($job['status'] === 'started' && !$locked) {
			// The worker died (FPM restart, OOM kill, reboot) without recording a result. Not stored:
			// the next MOVE for this upload starts a fresh job anyway.
			$job = JobStore::INTERRUPTED;
		}
		return new JSONResponse(array_intersect_key($job, array_flip(self::PUBLIC_FIELDS)));
	}
}
