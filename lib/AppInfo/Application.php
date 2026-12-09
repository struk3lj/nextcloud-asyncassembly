<?php

declare(strict_types=1);

namespace OCA\AsyncAssembly\AppInfo;

use OCA\AsyncAssembly\Listener\AddSabrePlugin;
use OCA\DAV\Events\SabrePluginAddEvent;
use OCP\AppFramework\App;
use OCP\AppFramework\Bootstrap\IBootContext;
use OCP\AppFramework\Bootstrap\IBootstrap;
use OCP\AppFramework\Bootstrap\IRegistrationContext;

class Application extends App implements IBootstrap {
	public const APP_ID = 'asyncassembly';

	public function __construct() {
		parent::__construct(self::APP_ID);
	}

	public function register(IRegistrationContext $context): void {
		$context->registerEventListener(SabrePluginAddEvent::class, AddSabrePlugin::class);
	}

	public function boot(IBootContext $context): void {
	}
}
