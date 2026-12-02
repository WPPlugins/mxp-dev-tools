<?php

namespace MxpDevTools;

if (!defined('ABSPATH')) {
	exit;
}

/**
 * Stable route names and timing limits for the Site Manager agent protocol.
 */
final class MDTSiteManagerProtocol {
	const REST_NAMESPACE = 'mxp-site-manager/v1';
	const SIGNATURE_TTL = 300;

	const HANDSHAKE_ROUTE = '/agent/handshake';
	const HEARTBEAT_ROUTE = '/agent/heartbeat';
	const CAPABILITIES_ROUTE = '/agent/capabilities';
	const INVENTORY_ROUTE = '/agent/inventory';
	const JOB_ROUTE = '/agent/job';
}
