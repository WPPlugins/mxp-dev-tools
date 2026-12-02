<?php

namespace MxpDevTools;

if (!defined('WPINC')) {
	die;
}

require_once dirname(__DIR__) . '/admin/class-screen-registry.php';
require_once dirname(__DIR__) . '/admin/class-view.php';
require_once dirname(__DIR__) . '/plugins-list.php';
require_once dirname(__DIR__) . '/db-optimize.php';
require_once dirname(__DIR__) . '/search-replace.php';
require_once dirname(__DIR__) . '/utility.php';
require_once dirname(__DIR__) . '/hooks-usage.php';
require_once dirname(__DIR__) . '/plugin-replace.php';
require_once dirname(__DIR__) . '/class-remote-request-policy.php';
require_once dirname(__DIR__) . '/class-administrative-access-policy.php';
require_once dirname(__DIR__) . '/main/trait-diagnostics.php';
require_once dirname(__DIR__) . '/main/trait-database-pages.php';
require_once dirname(__DIR__) . '/main/trait-content-tools.php';
