<?php

use Frytimo\Fusor\resources\attributes\http_get;
use Frytimo\Fusor\resources\classes\fusor_event;

class fusor_activated {
	#[http_get('/*.php', 'after')]
	public static function inject_marker(fusor_event $event): void {
		$data = $event->data;
		$html = (string) ($data['html'] ?? '');
		if (!self::is_html_document($html)) {
			return;
		}

		$marker = '<div id="fusor_active_marker" class="footer" style="display: block; text-align: center; font-size: 11px; line-height: 14px; margin-top: 2px;">Fusor active</div>';

		// Place the marker on its own line below the theme copyright inside #footer or #footer_login.
		$count = 0;
		$replaced = preg_replace('/(<div\s+id\s*=\s*["\']footer(?:_login)?["\'][^>]*>.*?)(<\/div>)/is', '$1' . $marker . '$2', $html, 1, $count);
		if ($replaced !== null) {
			$html = $replaced;
		}

		if ($replaced === null || $count === 0) {
			$body_end = strripos($html, '</body>');
			$html = $body_end === false
				? $html . $marker
				: substr_replace($html, $marker, $body_end, 0);
		}
		$data['html'] = $html;
		$event->data = $data;
	}

	private static function is_html_document(string $document): bool {
		foreach (headers_list() as $header) {
			if (stripos($header, 'Content-Type:') !== 0) {
				continue;
			}

			$content_type = strtolower(trim(explode(';', substr($header, 13), 2)[0]));
			return in_array($content_type, ['text/html', 'application/xhtml+xml'], true);
		}

		return preg_match('/^(?:\xEF\xBB\xBF)?\s*(?:<!doctype\s+html\b|<html\b)/i', $document) === 1;
	}
}
