<?php

declare(strict_types=1);

namespace OCA\AsyncAssembly\Listener;

use OCA\AsyncAssembly\Dav\AsyncMovePlugin;
use OCA\DAV\Events\SabrePluginAddEvent;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;

/** @template-implements IEventListener<SabrePluginAddEvent> */
class AddSabrePlugin implements IEventListener {
	public function __construct(
		private AsyncMovePlugin $plugin,
	) {
	}

	public function handle(Event $event): void {
		if ($event instanceof SabrePluginAddEvent) {
			$event->getServer()->addPlugin($this->plugin);
		}
	}
}
