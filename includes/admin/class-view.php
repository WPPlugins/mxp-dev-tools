<?php
/**
 * Small, namespaced render primitives for package-owned WordPress admin screens.
 *
 * @package MxpDevTools
 */

namespace MxpDevTools;

if (!defined('ABSPATH')) {
	exit;
}

final class MDTAdminView {
	public static function open_page($title, array $args = array()) {
		if (isset($args['opening_html'])) {
			return (string) $args['opening_html'];
		}
		$classes = isset($args['classes']) ? trim((string) $args['classes']) : '';
		$class_attribute = 'wrap' . ('' !== $classes ? ' ' . $classes : '');
		$id_attribute = isset($args['id']) && '' !== (string) $args['id'] ? ' id="' . esc_attr((string) $args['id']) . '"' : '';
		$heading_html = isset($args['heading_html'])
			? (string) $args['heading_html']
			: '<h1>' . (!empty($args['title_html']) ? (string) $title : esc_html((string) $title)) . '</h1>';
		return '<div class="' . esc_attr($class_attribute) . '"' . $id_attribute . '>' . $heading_html;
	}

	public static function close_page() {
		return '</div>';
	}

	public static function page($title, $render, array $args = array()) {
		echo self::open_page($title, $args);
		call_user_func($render);
		echo self::close_page();
	}

	public static function table($rows) {
		if (empty($rows)) {
			return __('<p>No data</p>', 'mxp-dev-tools');
		}
		$html = '<div class="mxp-admin-table-scroll"><table class="widefat striped mxp-admin-table">';
		$html .= '<thead><tr>';
		foreach ($rows[0] as $key => $value) {
			$html .= '<th>' . esc_html($key) . '</th>';
		}
		$html .= '</tr></thead><tbody>';
		foreach ($rows as $row) {
			$html .= '<tr>';
			foreach ($row as $value) {
				$html .= '<td align="center">' . $value . '</td>';
			}
			$html .= '</tr>';
		}
		$html .= '</tbody></table></div>';
		return $html;
	}

	public static function notice($type, $message, array $args = array()) {
		$classes = 'notice notice-' . sanitize_html_class((string) $type);
		if (!empty($args['inline'])) {
			$classes .= ' inline';
		}
		if (!empty($args['dismissible'])) {
			$classes .= ' is-dismissible';
		}
		$message_html = !empty($args['message_html']) ? (string) $message : esc_html((string) $message);
		return '<div class="' . esc_attr($classes) . '"><p>' . $message_html . '</p></div>';
	}

	public static function status_row($label, $value, $healthy, array $args = array()) {
		$width = isset($args['label_width']) ? absint($args['label_width']) : 0;
		$style = $width > 0 ? ' style="width:' . $width . 'px"' : '';
		return '<tr><th scope="row"' . $style . '>' . esc_html($label) . '</th><td><strong>' . esc_html($healthy ? '✓ ' : '✕ ') . esc_html($value) . '</strong></td></tr>';
	}

	public static function action_group($contents, $class_name) {
		return '<div class="' . esc_attr((string) $class_name) . '">' . (string) $contents . '</div>';
	}

	public static function tool_directory(array $definitions, $current_slug = '') {
		$category_labels = apply_filters('mxp_dev_tools_admin_category_labels', array(
			'plugins' => __('Plugins and Themes', 'mxp-dev-tools'),
			'content' => __('Content', 'mxp-dev-tools'),
			'diagnostics' => __('Diagnostics', 'mxp-dev-tools'),
			'database' => __('Database', 'mxp-dev-tools'),
		));
		$risk_labels = apply_filters('mxp_dev_tools_admin_risk_labels', array(
			'read' => __('Read-only', 'mxp-dev-tools'),
			'change' => __('Changes site', 'mxp-dev-tools'),
			'destructive' => __('Destructive', 'mxp-dev-tools'),
		));
		$groups = array();
		foreach ($definitions as $definition) {
			if (!isset($definition['slug'], $definition['page_title'], $definition['capability'])) {
				continue;
			}
			$category = isset($definition['category']) ? sanitize_key((string) $definition['category']) : '';
			if ('overview' === $category || !current_user_can($definition['capability'])) {
				continue;
			}
			if ('' === $category) {
				$category = 'other';
			}
			if (!isset($groups[$category])) {
				$groups[$category] = array();
			}
			$groups[$category][] = $definition;
		}
		if (empty($groups)) {
			return '';
		}

		$html = '<section class="mxp-toolbox-directory" aria-labelledby="mxp-toolbox-directory-title">';
		$html .= '<h2 id="mxp-toolbox-directory-title">' . esc_html__('Tools by Task', 'mxp-dev-tools') . '</h2>';
		$html .= '<p class="mxp-toolbox-directory__intro">' . esc_html__('Choose a task below. Risk labels identify tools that only inspect data, change the site, or perform destructive operations.', 'mxp-dev-tools') . '</p>';
		$html .= '<div class="mxp-toolbox-directory__groups">';
		foreach ($groups as $category => $items) {
			$category_label = isset($category_labels[$category]) ? $category_labels[$category] : ucwords(str_replace(array('-', '_'), ' ', $category));
			$html .= '<details class="mxp-toolbox-directory__group" open><summary><span>' . esc_html($category_label) . '</span><span class="mxp-toolbox-directory__count">' . esc_html((string) count($items)) . '</span></summary>';
			$html .= '<div class="mxp-toolbox-directory__items">';
			foreach ($items as $definition) {
				$risk = isset($definition['risk']) && isset($risk_labels[$definition['risk']]) ? $definition['risk'] : 'read';
				$classes = 'mxp-toolbox-directory__item mxp-toolbox-directory__item--' . sanitize_html_class($risk);
				$current = (string) $current_slug === (string) $definition['slug'] ? ' aria-current="page"' : '';
				$url = add_query_arg('page', $definition['slug'], admin_url('admin.php'));
				$html .= '<a class="' . esc_attr($classes) . '" href="' . esc_url($url) . '"' . $current . '>';
				$html .= '<span class="mxp-toolbox-directory__title">' . esc_html(wp_strip_all_tags($definition['page_title'])) . '</span>';
				$html .= '<span class="mxp-toolbox-directory__risk">' . esc_html($risk_labels[$risk]) . '</span></a>';
			}
			$html .= '</div></details>';
		}
		$html .= '</div></section>';
		return $html;
	}

	public static function key_value_card($title, array $rows, callable $format_value, $badge = '') {
		$html = '<div class="mxp-feedback-log-card"><h3>' . esc_html($title) . ('' !== $badge ? ' ' . $badge : '') . '</h3><dl class="mxp-feedback-log-kv">';
		foreach ($rows as $label => $value) {
			$html .= '<dt>' . esc_html($label) . '</dt><dd>' . call_user_func($format_value, $value) . '</dd>';
		}
		$html .= '</dl></div>';
		return $html;
	}
}
