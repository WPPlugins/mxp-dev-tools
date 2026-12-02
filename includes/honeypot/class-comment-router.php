<?php
/**
 * Routes WordPress comment forms to exactly one honeypot integration.
 *
 * @package MxpDevTools
 */

namespace MxpDevTools;

if (!defined('ABSPATH')) {
	exit;
}

final class MDTHoneypotCommentRouter {
	private $honeypot;
	private $routes = array();
	private $hooks_registered = false;

	public function __construct(MDTHoneypot $honeypot) {
		$this->honeypot = $honeypot;
	}

	/**
	 * Disabled routes still claim matching forms. This prevents a generic
	 * enabled route from silently protecting an integration that opted out.
	 */
	public function add_route($id, $matcher, $enabled, $display_text, $priority = 10) {
		if (!is_string($id)
			|| 1 !== preg_match('/\A[a-z0-9_-]{1,64}\z/', $id)
			|| isset($this->routes[$id])
			|| !is_callable($matcher)
			|| !is_string($display_text)) {
			return false;
		}
		$enabled = (bool) $enabled;

		$this->routes[$id] = array(
			'id' => $id,
			'matcher' => $matcher,
			'enabled' => $enabled,
			'display_text' => $display_text,
			'priority' => (int) $priority,
		);
		uasort($this->routes, array($this, 'compare_routes'));

		if ($enabled && !$this->hooks_registered) {
			$this->hooks_registered = true;
			$this->honeypot->register_action('comment', array($this, 'is_valid_comment_context'));
			add_action('comment_form', array($this, 'render_fields'));
			add_action('init', array($this, 'validate_request'), 1);
		}
		return true;
	}

	public function render_fields($post_id = 0) {
		$post_id = absint($post_id);
		$route = $this->resolve_route($post_id);
		if (0 === $post_id || null === $route || !$route['enabled']) {
			return;
		}
		echo $this->honeypot->render_fields('comment', (string) $post_id); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
	}

	public function validate_request() {
		if (!$this->is_comment_post_request()) {
			return;
		}

		$route = $this->submitted_route();
		if (null === $route || !$route['enabled']) {
			return;
		}

		$context = $this->submitted_post_id();
		$result = $this->honeypot->validate_submission('comment', $context);
		if (is_wp_error($result)) {
			wp_die($route['display_text'], 'Request blocked', array('response' => 403));
		}
	}

	public function is_valid_comment_context($context) {
		if (!is_string($context) || 1 !== preg_match('/\A[1-9][0-9]*\z/', $context)) {
			return false;
		}
		$route = $this->resolve_route((int) $context);
		return null !== $route && $route['enabled'];
	}

	private function compare_routes($left, $right) {
		if ($left['priority'] === $right['priority']) {
			return strcmp($left['id'], $right['id']);
		}
		return ($left['priority'] > $right['priority']) ? -1 : 1;
	}

	private function submitted_route() {
		if (!isset($_POST['comment_post_ID']) || !is_string($_POST['comment_post_ID'])) {
			return $this->first_enabled_route();
		}
		$post_id = wp_unslash($_POST['comment_post_ID']);
		if (1 !== preg_match('/\A[1-9][0-9]*\z/', $post_id)) {
			return $this->first_enabled_route();
		}
		return $this->resolve_route((int) $post_id);
	}

	private function submitted_post_id() {
		if (!isset($_POST['comment_post_ID']) || !is_string($_POST['comment_post_ID'])) {
			return '';
		}
		$post_id = wp_unslash($_POST['comment_post_ID']);
		return 1 === preg_match('/\A[1-9][0-9]*\z/', $post_id) ? $post_id : '';
	}

	private function resolve_route($post_id) {
		foreach ($this->routes as $route) {
			if (true === call_user_func($route['matcher'], $post_id)) {
				return $route;
			}
		}
		return null;
	}

	private function first_enabled_route() {
		foreach ($this->routes as $route) {
			if ($route['enabled']) {
				return $route;
			}
		}
		return null;
	}

	private function is_comment_post_request() {
		if (!isset($_SERVER['REQUEST_METHOD']) || 'POST' !== $_SERVER['REQUEST_METHOD']) {
			return false;
		}
		$script_name = isset($_SERVER['SCRIPT_NAME']) && is_string($_SERVER['SCRIPT_NAME'])
			? basename(wp_unslash($_SERVER['SCRIPT_NAME']))
			: '';
		return 'wp-comments-post.php' === $script_name;
	}
}
