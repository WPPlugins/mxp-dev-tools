<?php
/**
 * Honeypot integration for Contact Form 7.
 *
 * @package MxpDevTools
 */

namespace MxpDevTools;

if (!defined('ABSPATH')) {
	exit;
}

final class MDTHoneypotContactForm7 implements MDTHoneypotIntegration {
	const ACTION = 'contact_form_7';

	private $honeypot;
	private $enabled;

	public function __construct($enabled) {
		$this->enabled = (bool) $enabled;
	}

	public function id() {
		return 'contact-form-7';
	}

	public function register(MDTHoneypot $honeypot) {
		if (!$this->enabled) {
			return;
		}
		$this->honeypot = $honeypot;
		$this->honeypot->register_action(self::ACTION, array($this, 'context_is_allowed'));
		add_filter('wpcf7_form_elements', array($this, 'append_fields'));
		add_filter('wpcf7_spam', array($this, 'filter_spam'), 20, 2);
	}

	public function append_fields($content) {
		if (!is_string($content) || !function_exists('wpcf7_get_current_contact_form')) {
			return $content;
		}
		$contact_form = wpcf7_get_current_contact_form();
		if (!is_object($contact_form) || !is_callable(array($contact_form, 'id'))) {
			return $content;
		}
		$context = (string) absint($contact_form->id());
		if ('0' === $context) {
			return $content;
		}
		return $content . $this->honeypot->render_fields(self::ACTION, $context);
	}

	public function filter_spam($spam, $submission = null) {
		if ($spam) {
			return true;
		}
		// Contact Form 7 5.2.x passes only the spam flag. Newer releases also
		// pass the current submission as the second filter argument.
		if (null === $submission
			&& class_exists('WPCF7_Submission')
			&& is_callable(array('WPCF7_Submission', 'get_instance'))) {
			$submission = \WPCF7_Submission::get_instance();
		}
		if (!is_object($submission) || !is_callable(array($submission, 'get_contact_form')) || !is_callable(array($submission, 'get_posted_data'))) {
			return true;
		}

		$contact_form = $submission->get_contact_form();
		if (!is_object($contact_form) || !is_callable(array($contact_form, 'id'))) {
			return true;
		}
		$context = (string) absint($contact_form->id());
		$result = $this->honeypot->validate_submission(
			self::ACTION,
			$context,
			$_POST
		);
		if (!is_wp_error($result)) {
			return false;
		}

		if (is_callable(array($submission, 'add_spam_log'))) {
			$submission->add_spam_log(array(
				'agent' => 'mxp_dev_tools_honeypot',
				'reason' => 'Honeypot validation failed: ' . $result->get_error_code(),
			));
		}
		return true;
	}

	public function context_is_allowed($context) {
		if (1 !== preg_match('/\A[1-9][0-9]*\z/', $context) || !function_exists('wpcf7_contact_form')) {
			return false;
		}
		if (function_exists('wpcf7_get_current_contact_form')) {
			$current = wpcf7_get_current_contact_form();
			if (is_object($current) && is_callable(array($current, 'id')) && (string) $current->id() === $context) {
				return true;
			}
		}
		$contact_form = wpcf7_contact_form((int) $context);
		return is_object($contact_form)
			&& is_callable(array($contact_form, 'id'))
			&& (string) $contact_form->id() === $context;
	}
}
