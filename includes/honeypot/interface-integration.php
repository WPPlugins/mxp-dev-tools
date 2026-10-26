<?php
/**
 * Contract for honeypot integrations.
 *
 * @package MxpDevTools
 */

namespace MxpDevTools;

if (!defined('ABSPATH')) {
	exit;
}

interface MDTHoneypotIntegration {
	public function id();

	public function register(MDTHoneypot $honeypot);
}

/**
 * Optional contract for integrations sharing WordPress's comment endpoint.
 */
interface MDTHoneypotCommentIntegration extends MDTHoneypotIntegration {
	public function register_comment_route(MDTHoneypotCommentRouter $comment_router);
}
