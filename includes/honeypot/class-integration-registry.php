<?php
/**
 * Registers honeypot integrations through one stable contract.
 *
 * @package MxpDevTools
 */

namespace MxpDevTools;

if (!defined('ABSPATH')) {
	exit;
}

final class MDTHoneypotIntegrationRegistry {
	private $honeypot;
	private $comment_router;
	private $integrations = array();

	public function __construct(MDTHoneypot $honeypot, MDTHoneypotCommentRouter $comment_router) {
		$this->honeypot = $honeypot;
		$this->comment_router = $comment_router;
	}

	public function register_all($integrations) {
		if (!is_array($integrations)) {
			return array();
		}
		foreach ($integrations as $integration) {
			$this->register($integration);
		}
		return array_values($this->integrations);
	}

	public function register($integration) {
		if (!$integration instanceof MDTHoneypotIntegration) {
			return false;
		}
		$id = $integration->id();
		if (!is_string($id)
			|| 1 !== preg_match('/\A[a-z0-9_-]{1,64}\z/', $id)
			|| isset($this->integrations[$id])) {
			return false;
		}

		$integration->register($this->honeypot);
		if ($integration instanceof MDTHoneypotCommentIntegration) {
			$integration->register_comment_route($this->comment_router);
		}
		$this->integrations[$id] = $integration;
		return true;
	}
}
