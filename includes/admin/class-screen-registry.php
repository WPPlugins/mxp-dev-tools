<?php
/**
 * Package-wide registration and lookup for independently owned admin screens.
 *
 * @package MxpDevTools
 */

namespace MxpDevTools;

if (!defined('ABSPATH')) {
	exit;
}

final class MDTAdminScreenRegistry {
	private static $instance;
	private $definitions = array();
	private $hooks = array();

	private function __construct() {
	}

	public static function instance() {
		if (!(self::$instance instanceof self)) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	public function register_many($owner, array $definitions) {
		$owner = $this->normalize_owner($owner);
		$definitions = apply_filters('mxp_dev_tools_admin_screens', $definitions, $owner);
		if (!is_array($definitions)) {
			throw new \InvalidArgumentException('Admin screen definitions must remain an array.');
		}
		$hooks = array();
		foreach ($definitions as $definition) {
			$hooks[] = $this->register($owner, $definition);
		}
		return $hooks;
	}

	public function register($owner, array $definition) {
		$owner = $this->normalize_owner($owner);
		$definition = $this->normalize_definition($owner, $definition);
		$key = $owner . ':' . $definition['slug'];
		$this->definitions[$key] = $definition;

		if ('top' === $definition['type']) {
			$hook = add_menu_page(
				$definition['page_title'],
				$definition['menu_title'],
				$definition['capability'],
				$definition['slug'],
				$definition['callback'],
				$definition['icon']
			);
		} else {
			$hook = add_submenu_page(
				$definition['parent'],
				$definition['page_title'],
				$definition['menu_title'],
				$definition['capability'],
				$definition['slug'],
				$definition['callback']
			);
		}
		$this->hooks[$key] = $hook;
		return $hook;
	}

	public function definitions($owner = '') {
		if ('' === $owner) {
			return array_values($this->definitions);
		}
		$owner = $this->normalize_owner($owner);
		return array_values(array_filter($this->definitions, static function ($definition) use ($owner) {
			return $definition['owner'] === $owner;
		}));
	}

	public function slugs($owner = '') {
		return array_values(array_unique(array_column($this->definitions($owner), 'slug')));
	}

	public function hook($owner, $slug) {
		$key = $this->normalize_owner($owner) . ':' . sanitize_key((string) $slug);
		return isset($this->hooks[$key]) ? $this->hooks[$key] : '';
	}

	public static function current_page_slug() {
		return isset($_GET['page']) ? sanitize_key(wp_unslash($_GET['page'])) : '';
	}

	public static function is_current_page($slugs) {
		$slugs = is_array($slugs) ? $slugs : array($slugs);
		return in_array(self::current_page_slug(), $slugs, true);
	}

	private function normalize_owner($owner) {
		$owner = sanitize_key((string) $owner);
		if ('' === $owner) {
			throw new \InvalidArgumentException('Admin screen owner must not be empty.');
		}
		return $owner;
	}

	private function normalize_definition($owner, array $definition) {
		$required = array('page_title', 'menu_title', 'capability', 'slug', 'callback');
		foreach ($required as $key) {
			if (!array_key_exists($key, $definition)) {
				throw new \InvalidArgumentException('Missing admin screen definition key: ' . $key);
			}
		}
		$slug = sanitize_key((string) $definition['slug']);
		if ('' === $slug || $slug !== (string) $definition['slug']) {
			throw new \InvalidArgumentException('Admin screen slug must be a normalized non-empty key.');
		}
		$capability = trim((string) $definition['capability']);
		if ('' === $capability || !is_callable($definition['callback'])) {
			throw new \InvalidArgumentException('Admin screen capability and callback must be valid.');
		}
		$type = isset($definition['type']) ? (string) $definition['type'] : 'submenu';
		if (!in_array($type, array('top', 'submenu'), true)) {
			throw new \InvalidArgumentException('Admin screen type must be top or submenu.');
		}
		$parent = isset($definition['parent']) ? (string) $definition['parent'] : '';
		if ('submenu' === $type && '' === $parent) {
			throw new \InvalidArgumentException('Submenu screens require a parent slug.');
		}
		return array(
			'owner' => $owner,
			'type' => $type,
			'parent' => $parent,
			'page_title' => (string) $definition['page_title'],
			'menu_title' => (string) $definition['menu_title'],
			'capability' => $capability,
			'slug' => $slug,
			'callback' => $definition['callback'],
			'icon' => isset($definition['icon']) ? (string) $definition['icon'] : '',
			'category' => isset($definition['category']) ? sanitize_key((string) $definition['category']) : '',
			'risk' => isset($definition['risk']) ? sanitize_key((string) $definition['risk']) : 'read',
		);
	}
}
