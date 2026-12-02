<?php
namespace MxpDevTools;

if (!defined('ABSPATH')) {
	exit;
}

require_once __DIR__ . '/site-manager/class-protocol.php';
require_once __DIR__ . '/site-manager/trait-console-store.php';
require_once __DIR__ . '/site-manager/trait-console-remote.php';
require_once __DIR__ . '/site-manager/trait-console-agent.php';
require_once __DIR__ . '/site-manager/trait-console-jobs.php';

class MDTSiteManagerConsole {
	use MDTSiteManagerConsoleStore;
	use MDTSiteManagerConsoleRemote;
	use MDTSiteManagerConsoleAgent;
	use MDTSiteManagerConsoleJobs;

	const SCHEMA_VERSION = '1.1.0';
	const REST_NAMESPACE = MDTSiteManagerProtocol::REST_NAMESPACE;
	const SIGNATURE_TTL = MDTSiteManagerProtocol::SIGNATURE_TTL;
	private $manager;
	private $tables = null;
	private $actions = array(
		'heartbeat' => array('risk' => 0, 'route' => MDTSiteManagerProtocol::HEARTBEAT_ROUTE, 'label' => 'Heartbeat'),
		'capabilities' => array('risk' => 0, 'route' => MDTSiteManagerProtocol::CAPABILITIES_ROUTE, 'label' => 'Capabilities'),
		'inventory' => array('risk' => 0, 'route' => MDTSiteManagerProtocol::INVENTORY_ROUTE, 'label' => 'Inventory'),
		'refresh_snapshot' => array('risk' => 1, 'route' => MDTSiteManagerProtocol::JOB_ROUTE, 'label' => 'Refresh Snapshot'),
		'clear_object_cache' => array('risk' => 1, 'route' => MDTSiteManagerProtocol::JOB_ROUTE, 'label' => 'Clear Object Cache'),
		'flush_rewrite_rules' => array('risk' => 1, 'route' => MDTSiteManagerProtocol::JOB_ROUTE, 'label' => 'Flush Rewrite Rules'),
		'trigger_cron' => array('risk' => 1, 'route' => MDTSiteManagerProtocol::JOB_ROUTE, 'label' => 'Trigger WP-Cron'),
		'rotate_pair_credential' => array('risk' => 1, 'route' => MDTSiteManagerProtocol::JOB_ROUTE, 'label' => 'Rotate Pair Credential'),
		'issue_login_ticket' => array('risk' => 1, 'route' => MDTSiteManagerProtocol::JOB_ROUTE, 'label' => 'Issue Login Ticket'),
		'install_plugin' => array('risk' => 2, 'route' => MDTSiteManagerProtocol::JOB_ROUTE, 'label' => 'Install Plugin'),
		'update_plugin' => array('risk' => 2, 'route' => MDTSiteManagerProtocol::JOB_ROUTE, 'label' => 'Update Plugin'),
		'update_theme' => array('risk' => 2, 'route' => MDTSiteManagerProtocol::JOB_ROUTE, 'label' => 'Update Theme'),
		'update_core_minor' => array('risk' => 2, 'route' => MDTSiteManagerProtocol::JOB_ROUTE, 'label' => 'Update WordPress Core'),
		'activate_plugin' => array('risk' => 2, 'route' => MDTSiteManagerProtocol::JOB_ROUTE, 'label' => 'Activate Plugin'),
		'deactivate_plugin' => array('risk' => 2, 'route' => MDTSiteManagerProtocol::JOB_ROUTE, 'label' => 'Deactivate Plugin'),
	);

	public function __construct($manager) {
		$this->manager = $manager;
	}

}
