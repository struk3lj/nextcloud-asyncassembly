<?php

declare(strict_types=1);

namespace OCA\AsyncAssembly\Dav;

use Sabre\HTTP\ResponseInterface;
use Sabre\HTTP\Sapi;

/** Swallows Sabre's response after the real one was already sent with fastcgi_finish_request(). */
class NullSapi extends Sapi {
	public static function sendResponse(ResponseInterface $response) {
	}
}
