<?php

namespace MxpDevTools;

if (!defined('ABSPATH')) {
	exit;
}

require_once dirname(__DIR__) . '/admin/class-screen-registry.php';
require_once dirname(__DIR__) . '/admin/class-view.php';
require_once dirname(__DIR__) . '/site-manager/trait-admin.php';
require_once dirname(__DIR__) . '/site-manager/trait-site-protocol.php';
require_once dirname(__DIR__) . '/site-manager/trait-transport.php';
require_once dirname(__DIR__) . '/site-manager/trait-lifecycle.php';
require_once dirname(__DIR__) . '/class-site-manager-console.php';
