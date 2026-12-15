<?php
defined('BASEPATH') OR exit('No direct script access allowed');

class Order extends MY_Controller {

	/**
	 * One-time submit tokens (pool). Same customer can place many orders;
	 * this only blocks accidental double-submit / stale Back-button posts.
	 * A pool keeps older form tabs + SW prefetches valid until one is used.
	 */
	private function order_submit_token()
	{
		$this->load->library('session');
		$tokens = $this->session->userdata('order_submit_tokens');
		if ( ! is_array($tokens))
		{
			$tokens = array();
		}
		// Migrate legacy single-token session key.
		$legacy = (string) $this->session->userdata('order_submit_token');
		if ($legacy !== '')
		{
			$tokens[] = $legacy;
			$this->session->unset_userdata('order_submit_token');
		}

		$token = function_exists('random_bytes')
			? bin2hex(random_bytes(16))
			: md5(uniqid('', TRUE));
		$tokens[] = $token;
		$tokens = array_values(array_unique($tokens));
		// Prefetch / multi-tab / SW can mint several tokens — keep a wider pool.
		if (count($tokens) > 24)
		{
			$tokens = array_slice($tokens, -24);
		}
		$this->session->set_userdata('order_submit_tokens', $tokens);
		return $token;
	}

	/**
	 * Fresh one-time token for Order form (JSON).
	 * Cached/SW HTML often carries a dead token — client refreshes before save.
	 */
	public function fresh_submit_token()
	{
		$this->require_login(TRUE);
		$token = $this->order_submit_token();
		$this->output
			->set_content_type('application/json')
			->set_output(json_encode(array(
				'ok' => TRUE,
				'token' => $token,
			)));
	}

	private function is_valid_order_submit_token()
	{
		$this->load->library('session');
		$post_token = (string) $this->input->post('order_submit_token', TRUE);
		if ($post_token === '')
		{
			return FALSE;
		}

		$tokens = $this->session->userdata('order_submit_tokens');
		if ( ! is_array($tokens))
		{
			$tokens = array();
		}
		$legacy = (string) $this->session->userdata('order_submit_token');
		if ($legacy !== '')
		{
			$tokens[] = $legacy;
			$this->session->unset_userdata('order_submit_token');
		}

		$matched = FALSE;
		$remaining = array();
		foreach ($tokens as $t)
		{
			$t = (string) $t;
			if ($t === '')
			{
				continue;
			}
			if ( ! $matched && hash_equals($t, $post_token))
			{
				$matched = TRUE;
				continue; // consume this token only
			}
			$remaining[] = $t;
		}

		$this->session->set_userdata('order_submit_tokens', $remaining);
		return $matched;
	}

	private function business_config()
	{
		$this->load->model('Business_config_model');
		return $this->Business_config_model->get_config();
	}

	/**
	 * Enforce daily / per-date booking qty limit by return date.
	 * @return bool TRUE if booking is allowed
	 */
	private function assert_booking_limit_ok($return_date, $qty, $exclude_order_trnno = 0)
	{
		$this->load->model('Booking_limit_model');
		$check = $this->Booking_limit_model->check_can_book($return_date, $qty, $exclude_order_trnno);
		if ( ! empty($check['ok']))
		{
			return TRUE;
		}
		$this->session->set_flashdata('suss', 'booking_limit');
		$this->session->set_flashdata('booking_limit_info', array(
			'limit' => isset($check['limit']) ? (int) $check['limit'] : 0,
			'booked' => isset($check['booked']) ? (int) $check['booked'] : 0,
			'remaining' => isset($check['remaining']) ? (int) $check['remaining'] : 0,
			'return_date' => date('Y-m-d', strtotime((string) $return_date)),
		));
		return FALSE;
	}

	private static $order_garment_types = array('Kurta', 'Pajama', 'Pent', 'Shirt', 'Coat', 'PentCoat', 'Waistcoat');

	private function _order_print_slips_data($trnno)
	{
		$trnno = (int) $trnno;
		$business_config = $this->business_config();
		$embroidery = $this->master_data->get_dat(array('embroidery'));
		$style = $this->master_data->get_dat(array('style'));
		$suit = $this->master_data->get_dat(array('suit'));
		$print_img_base = rtrim(str_replace('\\', '/', FCPATH), '/').'/';

		// One slip per order: measurements once + every suit line on the same page.
		$where = 'order_mst.trnno = '.$trnno;
		$order = $this->order_query->get_order($where);
		if (empty($order))
		{
			return array();
		}

		// سابقه بقایا — other orders' unpaid for this customer (print header).
		$customer_code = 0;
		$first = $order[0];
		if (isset($first->Customerno) && (int) $first->Customerno > 0)
		{
			$customer_code = (int) $first->Customerno;
		}
		elseif (isset($first->customer_code) && (int) $first->customer_code > 0)
		{
			$customer_code = (int) $first->customer_code;
		}
		$prev_balance = $this->order_query->get_customer_previous_balance($customer_code, $trnno);
		foreach ($order as $line)
		{
			$line->prev_balance = $prev_balance;
		}

		$types = array();
		foreach ($order as $line)
		{
			$type = isset($line->type) ? trim((string) $line->type) : '';
			if ($type !== '' && ! in_array($type, $types, TRUE))
			{
				$types[] = $type;
			}
		}

		$ordered_types = array();
		foreach (self::$order_garment_types as $type)
		{
			if (in_array($type, $types, TRUE))
			{
				$ordered_types[] = $type;
			}
		}
		foreach ($types as $type)
		{
			if ( ! in_array($type, $ordered_types, TRUE))
			{
				$ordered_types[] = $type;
			}
		}

		$primary_type = ! empty($ordered_types) ? $ordered_types[0] : 'Kurta';

		return array(
			array(
				'embroidery' => $embroidery,
				'style' => $style,
				'suit' => $suit,
				'order' => $order,
				'type' => $primary_type,
				'types' => $ordered_types,
				'business_config' => $business_config,
				'SR' => 1,
				'pdf_mode' => FALSE,
				'print_img_base' => $print_img_base,
				'prev_balance' => $prev_balance,
			),
		);
	}

	private function _render_order_print_slips($trnno)
	{
		$trnno = (int) $trnno;
		$slips = $this->_order_print_slips_data($trnno);
		if ( ! empty($slips))
		{
			foreach ($slips as $slip)
			{
				$slip['pdf_mode'] = FALSE;
				$this->load->view('order_print', $slip);
			}
			return TRUE;
		}
		$data['trnno'] = $trnno;
		$data['order_header'] = $this->order_query->get_order_header($trnno);
		$this->load->view('order_print_missing', $data);
		return FALSE;
	}

	private function _normalize_whatsapp_phone($phone)
	{
		$digits = preg_replace('/\D+/', '', (string) $phone);
		if ($digits === '')
		{
			return '';
		}
		if (strpos($digits, '92') === 0 && strlen($digits) >= 12)
		{
			return $digits;
		}
		if ($digits[0] === '0' && strlen($digits) >= 11)
		{
			return '92'.substr($digits, 1);
		}
		if (strlen($digits) === 10 && $digits[0] === '3')
		{
			return '92'.$digits;
		}

		return $digits;
	}

	private function _load_composer_autoload()
	{
		$autoload = FCPATH.'vendor-php/autoload.php';
		if ( ! is_file($autoload))
		{
			throw new Exception('Composer autoload not found. Run composer install.');
		}
		require_once $autoload;
	}

	private function _pdf_print_styles()
	{
		// Match on-screen Order Print (A4 classic slip) for WhatsApp mobile view.
		return '
body, .pdf-body { margin: 0; padding: 0; color: #000; direction: ltr; font-family: xbriyaz, lateef, sans-serif; font-size: 11pt; }
.pdf-slip, .page-wrapper, .container-fluid, .col-md-14 { width: 100%; max-width: 100%; }
.pdf-struct, .pdf-struct td, .pdf-struct th { font-family: xbriyaz, lateef, sans-serif; }
.pdf-brand-badge { background: #0f172a; color: #fff; font-weight: bold; font-size: 9pt; padding: 6px 10px; border-radius: 5px; line-height: 1.35; }
.print-slip-panel { border: 1.5px solid #475569; padding: 5px 7px; margin-bottom: 6px; }
.print-slip-panel__head { font-weight: bold; font-size: 13pt; text-align: center; direction: rtl; margin: 0 0 5px; padding: 4px; background: #e2e8f0; border-bottom: 1.5px solid #475569; }
.print-slip-meas__heading { font-size: 11pt; font-weight: bold; text-align: center; direction: rtl; margin: 4px 0 3px; border-bottom: 1px solid #64748b; padding-bottom: 2px; }
.print-suit-card, .print-suit-card--classic { border: none; margin: 0 0 3px; padding: 2px 0; page-break-inside: avoid; }
.print-suit-classic__detail { direction: rtl; text-align: right; font-size: 11pt; font-weight: bold; line-height: 1.65; padding: 2px 0 3px; }
.print-suit-classic__note-brack { font-weight: 900; font-size: 1.35em; color: #000; }
.print-suit-classic__rule { border-bottom: 1px dotted #111; height: 0; margin: 1px 0; }
.print-suit-classic__meta { width: 100%; margin-top: 3px; }
.print-suit-classic__price { font-weight: bold; font-size: 11pt; }
.print-suit-classic__pockets { direction: rtl; text-align: right; font-size: 10.5pt; font-weight: bold; line-height: 1.55; }
.print-suit-classic__sep { display: block; width: 100%; border-bottom: 2.5px solid #000; margin: 5px 0 4px; height: 0; }
.print-suit-classic__fabric { display: inline-block; vertical-align: middle; }
.print-suit-classic__fabric img { width: 34px !important; height: 24px !important; max-width: 34px !important; max-height: 24px !important; border: 1px solid #777; }
img { max-width: 96px; }
.pdf-header img { max-width: 170px !important; height: auto !important; }
.pdf-info-table img { width: 64px !important; height: 64px !important; max-width: 64px !important; max-height: 64px !important; }
.print-suit-no, .print-suit-card__color, .print-suit-card__suit-end { font-weight: bold; }
.pdf-body-grid { width: 100%; table-layout: fixed; border-collapse: collapse; margin-top: 4px; }
.pdf-col-meas { width: 38%; vertical-align: top; padding-right: 5px; }
.pdf-col-suits { width: 62%; vertical-align: top; padding-left: 4px; }
.pdf-meas-table { width: 100%; border-collapse: collapse; table-layout: fixed; }
.pdf-meas-cell { font-size: 10.5pt !important; padding: 4px 7px !important; border-bottom: 1px solid #1e293b; direction: rtl; text-align: right; font-weight: bold; }
.pdf-meas-num { font-size: 11.5pt !important; font-weight: bold; direction: ltr; }
.pdf-footer-holiday { font-size: 13pt; font-weight: bold; background: #cbd5e1; padding: 6px; text-align: center; }
.pdf-footer-terms { font-size: 9.5pt; font-weight: bold; text-align: right; direction: rtl; }
.pdf-meas-note-full { direction: rtl; text-align: right; font-size: 11pt; font-weight: bold; border-bottom: 1.5px solid #000; padding: 5px 4px; margin: 6px 0 4px; }
.urd, .ur { font-family: xbriyaz, lateef, sans-serif; font-weight: bold; direction: rtl; text-align: right; }
';
	}

	/**
	 * Pick a writable mPDF temp dir (cache may be owned by root after deploy).
	 */
	private function _resolve_mpdf_temp_dir()
	{
		$candidates = array(
			APPPATH.'cache/mpdf',
			FCPATH.'uploads/orders/mpdf_tmp',
			rtrim(sys_get_temp_dir(), '/\\').DIRECTORY_SEPARATOR.'darzi_mpdf',
		);
		foreach ($candidates as $dir)
		{
			$dir = rtrim(str_replace('\\', '/', (string) $dir), '/');
			if ($dir === '')
			{
				continue;
			}
			if ( ! is_dir($dir))
			{
				@mkdir($dir, 0775, TRUE);
			}
			if (is_dir($dir) && is_writable($dir))
			{
				return $dir;
			}
		}
		return '';
	}

	private function _create_order_mpdf($tempDir)
	{
		$defaultConfig = (new \Mpdf\Config\ConfigVariables())->getDefaults();
		$fontDirs = $defaultConfig['fontDir'];
		$fontDirs[] = FCPATH.'application/fonts';

		$defaultFontConfig = (new \Mpdf\Config\FontVariables())->getDefaults();
		$fontData = $defaultFontConfig['fontdata'];

		$fontData['lateef'] = array(
			'R' => 'LateefRegOT.ttf',
			'useOTL' => 0xFF,
			'useKashida' => 75,
		);
		$fontData['xbriyaz'] = array(
			'R' => 'XB Riyaz.ttf',
			'useOTL' => 0xFF,
			'useKashida' => 75,
		);

		// Same page geometry as on-screen Order Print "A4 Size" (210×297mm).
		$mpdf = new \Mpdf\Mpdf(array(
			'mode' => 'utf-8',
			'format' => 'A4',
			'margin_left' => 10,
			'margin_right' => 10,
			'margin_top' => 8,
			'margin_bottom' => 8,
			'tempDir' => $tempDir,
			'fontDir' => $fontDirs,
			'fontdata' => $fontData,
			'default_font' => 'xbriyaz',
			'default_font_size' => 11,
			'autoScriptToLang' => FALSE,
			'autoLangToFont' => FALSE,
			'img_dpi' => 96,
			'shrink_tables_to_fit' => 1,
		));
		$mpdf->SetDirectionality('ltr');

		return $mpdf;
	}

	private function _generate_order_pdf_html($trnno)
	{
		$slips = $this->_order_print_slips_data($trnno);
		if (empty($slips))
		{
			return '';
		}

		$html = '<!DOCTYPE html><html lang="ur" dir="ltr"><head><meta charset="UTF-8"><style>'
			.$this->_pdf_print_styles()
			.'</style></head><body class="pdf-body">';

		// Same template as on-screen order print slip (pdf_mode).
		foreach ($slips as $data)
		{
			$data['pdf_mode'] = TRUE;
			$html .= $this->load->view('order_print', $data, TRUE);
			break;
		}

		$html .= '</body></html>';

		return $html;
	}

	/**
	 * Classic Order Print HTML (exact same markup/CSS as on-screen A4 slip).
	 */
	private function _generate_order_capture_html($trnno)
	{
		$slips = $this->_order_print_slips_data($trnno);
		if (empty($slips))
		{
			return '';
		}
		$data = $slips[0];
		$data['pdf_mode'] = FALSE;
		$data['capture_mode'] = TRUE;
		$data['capture_asset_base'] = 'http://127.0.0.1/';
		ob_start();
		$html = $this->load->view('order_print', $data, TRUE);
		$leaked = ob_get_clean();
		if ($leaked !== '')
		{
			log_message('error', 'order capture html leak: '.$leaked);
		}
		return (string) $html;
	}

	private function _chromium_bin()
	{
		$candidates = array('/snap/bin/chromium', '/usr/bin/chromium-browser', '/usr/bin/chromium');
		foreach ($candidates as $bin)
		{
			if ($bin !== '' && (is_executable($bin) || is_link($bin)))
			{
				return $bin;
			}
		}
		return '';
	}

	/**
	 * Map Urdu letters that Chromium PDF often renders as □ to lookalike letters.
	 */
	private function _chromium_pdf_safe_urdu($html)
	{
		$html = (string) $html;
		if ($html === '')
		{
			return $html;
		}
		// Chromium PDF often draws □ for these even when text extract works.
		$replace = array(
			json_decode('"\u06D2"') => json_decode('"\u06CC"'), // ے → ی (نیچے)
			json_decode('"\u06C1"') => json_decode('"\u0647"'), // ہ → ه (پانچہ/کہنی/ہیپ)
			json_decode('"\u06C2"') => json_decode('"\u0647"'),
			json_decode('"\u06C0"') => json_decode('"\u0647"'),
			json_decode('"\u06BE"') => json_decode('"\u0647"'), // ھ → ه (چھاتی/گھیر)
		);
		return strtr($html, $replace);
	}

	/**
	 * Print classic Order Print page via Chromium → pixel-matched A4 PDF for WhatsApp.
	 * Uses /usr/local/bin/darzi-chrome-pdf (sudo) because snap Chromium cannot run as www-data.
	 */
	private function _generate_order_pdf_chromium($trnno, $filepath)
	{
		$wrapper = '/usr/local/bin/darzi-chrome-pdf';
		$chrome = $this->_chromium_bin();
		if ( ! is_executable($wrapper) && $chrome === '')
		{
			return FALSE;
		}
		$html = $this->_generate_order_capture_html($trnno);
		if ($html === '')
		{
			return FALSE;
		}
		// Chromium PDF font subset often draws □ for Urdu ے/ہ/ھ even when cmap exists.
		$html = $this->_chromium_pdf_safe_urdu($html);

		$pub_dir = FCPATH.'uploads/orders/chrome_pdf';
		if ( ! is_dir($pub_dir) && ! @mkdir($pub_dir, 0755, TRUE))
		{
			return FALSE;
		}
		$html_name = 'order_'.(int) $trnno.'.html';
		$html_path = rtrim($pub_dir, '/').'/'.$html_name;
		if (@file_put_contents($html_path, $html) === FALSE)
		{
			return FALSE;
		}
		@chmod($html_path, 0644);

		$url = 'http://127.0.0.1/uploads/orders/chrome_pdf/'.$html_name;
		$out = array();
		$code = 0;
		if (is_executable($wrapper))
		{
			$cmd = 'sudo -n '.escapeshellarg($wrapper).' '.escapeshellarg($url).' '.escapeshellarg($filepath).' 2>&1';
			@exec($cmd, $out, $code);
		}
		else
		{
			// CLI/root path — call Chromium directly.
			$tmp_dir = '/root/chrome_pdf';
			if ( ! is_dir($tmp_dir))
			{
				@mkdir($tmp_dir, 0755, TRUE);
			}
			$tmp_pdf = $tmp_dir.'/order_'.(int) $trnno.'.pdf';
			@unlink($tmp_pdf);
			$cmd = escapeshellcmd($chrome)
				.' --headless --disable-gpu --no-sandbox --allow-insecure-localhost'
				.' --virtual-time-budget=20000'
				.' --font-render-hinting=none'
				.' --no-pdf-header-footer'
				.' --print-to-pdf='.escapeshellarg($tmp_pdf)
				.' '.escapeshellarg($url)
				.' 2>&1';
			@exec($cmd, $out, $code);
			if (is_file($tmp_pdf) && filesize($tmp_pdf) > 64)
			{
				@copy($tmp_pdf, $filepath);
				@unlink($tmp_pdf);
			}
		}
		if ( ! is_file($filepath) || filesize($filepath) < 64)
		{
			log_message('error', 'chromium pdf failed code='.$code.' out='.substr(implode("\n", $out), 0, 500));
			return FALSE;
		}
		@chmod($filepath, 0644);
		return TRUE;
	}

	private function _get_order_customer_phone($trnno)
	{
		$trnno = (int) $trnno;
		$q = $this->db->select('customer.Phone, customer.name')
			->from('order_mst')
			->join('measurement', 'measurement.code = order_mst.naap_no')
			->join('customer', 'customer.code = measurement.customer_code')
			->where('order_mst.trnno', $trnno)
			->limit(1)
			->get();
		if ($q->num_rows() === 0)
		{
			return '';
		}

		return (string) $q->row()->Phone;
	}

	private function _get_order_customer_name($trnno)
	{
		$trnno = (int) $trnno;
		$q = $this->db->select('customer.name')
			->from('order_mst')
			->join('measurement', 'measurement.code = order_mst.naap_no')
			->join('customer', 'customer.code = measurement.customer_code')
			->where('order_mst.trnno', $trnno)
			->limit(1)
			->get();
		if ($q->num_rows() === 0)
		{
			return '';
		}

		return trim((string) $q->row()->name);
	}

	private function _order_whatsapp_pdf_filename($trnno, $customer_name = '')
	{
		$trnno = (int) $trnno;
		$safe = preg_replace('/[^A-Za-z0-9_-]+/', '_', (string) $customer_name);
		$safe = trim((string) $safe, '_');
		if ($safe !== '')
		{
			$safe = substr($safe, 0, 40);
			return 'DarziBaba_Order_'.$trnno.'_'.$safe.'.pdf';
		}

		return 'DarziBaba_Order_'.$trnno.'.pdf';
	}

	private function _order_whatsapp_caption($trnno, $customer_name = '')
	{
		$trnno = (int) $trnno;
		$name = trim((string) $customer_name);
		$greeting = $name !== '' ? ('السلام علیکم '.$name.'،') : 'السلام علیکم،';

		return $greeting."\n"
			.'آپ کا آرڈر #'.$trnno." کامیابی سے رجسٹر ہو گیا ہے۔\n"
			."مکمل آرڈر، ناپ اور سوٹ کی تفصیلات منسلک PDF میں موجود ہیں۔\n"
			.'شکریہ — درزی بابا';
	}

	public function order_whatsapp_pdf()
	{
		$this->load->helper('url');
		$this->load->library('session');
		$this->load->library('notification_service');
		@ini_set('display_errors', '0');
		while (ob_get_level() > 0)
		{
			ob_end_clean();
		}
		header('Content-Type: application/json; charset=UTF-8');

		if ( ! $this->session->userdata('user'))
		{
			echo json_encode(array('success' => FALSE, 'message' => 'Session expired. Please log in again.'));
			return;
		}

		$trnno = (int) $this->input->post('trnno', TRUE);
		if ($trnno <= 0)
		{
			echo json_encode(array('success' => FALSE, 'message' => 'Invalid order number.'));
			return;
		}

		$posted_phone = trim((string) $this->input->post('phone', TRUE));
		$saved_phone = $this->_get_order_customer_phone($trnno);
		$phone = $this->_normalize_whatsapp_phone($posted_phone !== '' ? $posted_phone : $saved_phone);
		if ($phone === '' || strlen($phone) < 11)
		{
			echo json_encode(array('success' => FALSE, 'message' => 'WhatsApp number is missing or invalid.'));
			return;
		}

		$customer_name = $this->_get_order_customer_name($trnno);
		$caption = $this->_order_whatsapp_caption($trnno, $customer_name);

		try
		{
			@ini_set('memory_limit', '256M');
			@set_time_limit(90);

			$dir = FCPATH.'uploads/orders/';
			if ( ! is_dir($dir) && ! @mkdir($dir, 0755, TRUE))
			{
				echo json_encode(array('success' => FALSE, 'message' => 'PDF folder not writable (uploads/orders).'));
				return;
			}
			if ( ! is_writable($dir))
			{
				echo json_encode(array('success' => FALSE, 'message' => 'PDF folder not writable (uploads/orders).'));
				return;
			}

			$filename = $this->_order_whatsapp_pdf_filename($trnno, $customer_name);
			$filepath = $dir.$filename;
			// Keep a stable alias for download by order number.
			$alias = $dir.'order_'.$trnno.'.pdf';
			$reused = FALSE;
			// Layout v9 = safe Urdu letter map (ے/ہ → ی/ه) to kill Chromium □ boxes.
			$pdf_layout_ver = 19;
			$ver_marker = $dir.'.pdf_layout_v'.$pdf_layout_ver;
			$layout_ok = is_file($ver_marker);
			// Reuse a fresh PDF (2 min) only when current layout version is active.
			if (
				$layout_ok
				&& is_file($alias)
				&& filesize($alias) > 64
				&& (time() - (int) filemtime($alias)) < 120
			)
			{
				$filepath = $alias;
				$filename = 'order_'.$trnno.'.pdf';
				$reused = TRUE;
			}
			else
			{
				@file_put_contents($ver_marker, (string) $pdf_layout_ver);
				$made = $this->_generate_order_pdf_chromium($trnno, $filepath);
				if ( ! $made)
				{
					// Fallback: mPDF table layout (older path).
					$this->_load_composer_autoload();
					ob_start();
					$html = $this->_generate_order_pdf_html($trnno);
					$leaked = ob_get_clean();
					if ($leaked !== '')
					{
						log_message('error', 'order_whatsapp_pdf view leak: '.$leaked);
					}
					if ($html === '')
					{
						echo json_encode(array('success' => FALSE, 'message' => 'Order not found.'));
						return;
					}

					$tempDir = $this->_resolve_mpdf_temp_dir();
					if ($tempDir === '')
					{
						echo json_encode(array(
							'success' => FALSE,
							'message' => 'PDF temp folder not writable. Server pe uploads/orders permissions fix karein.',
						));
						return;
					}

					$mpdf = $this->_create_order_mpdf($tempDir);
					$mpdf->showImageErrors = FALSE;
					$mpdf->WriteHTML($html);
					$mpdf->Output($filepath, \Mpdf\Output\Destination::FILE);
				}
				if ( ! is_file($filepath) || filesize($filepath) < 64)
				{
					echo json_encode(array('success' => FALSE, 'message' => 'PDF file was not written. Check disk space/permissions.'));
					return;
				}
				@copy($filepath, $alias);
			}

			// Queue is the delivery record (retry/cron). Send happens right after response.
			$queued = $this->notification_service->queue_document($phone, $caption, $filepath, array(
				'event_type' => 'order_pdf_document',
				'order_id' => $trnno,
				'trigger_source' => 'order_whatsapp_pdf',
			));
			if (empty($queued['queued']))
			{
				$skip = isset($queued['skipped']) ? (string) $queued['skipped'] : 'queue_failed';
				echo json_encode(array(
					'success' => FALSE,
					'message' => ($skip === 'tables_missing')
						? 'Notification queue is not installed. Run notification_automation.sql.'
						: 'Could not queue WhatsApp PDF.',
					'detail' => $skip,
					'download_url' => site_url('Order/order_pdf_download/'.$trnno),
					'filename' => $filename,
				));
				return;
			}

			$queue_id = isset($queued['queue_id']) ? (int) $queued['queue_id'] : 0;

			// Instant circuit check only — never block UI on /status or WA send.
			$this->load->library('whatsapp_bridge');
			$circuit_open = $this->whatsapp_bridge->is_circuit_open();
			$bridge_enabled = $this->whatsapp_bridge->is_enabled();
			$can_try_send = $bridge_enabled && ! $circuit_open && $queue_id > 0;

			if ($can_try_send)
			{
				$fail_msg = $reused
					? 'PDF ready — WhatsApp pe bhej rahe hain.'
					: 'PDF ban gaya — WhatsApp pe bhej rahe hain.';
				$bridge_detail = '';
			}
			elseif ($circuit_open || ! $bridge_enabled)
			{
				$fail_msg = 'PDF queue mein hai. WhatsApp bridge band/recovering — Start bridge / Restart, phir Process pending queue.';
				$bridge_detail = $circuit_open ? 'circuit_open' : 'bridge_disabled';
			}
			else
			{
				$fail_msg = 'PDF queue mein hai — bridge ready hone par auto-send hoga.';
				$bridge_detail = 'bridge_not_ready';
			}

			echo json_encode(array(
				'success' => TRUE,
				'sent' => FALSE,
				'queued' => TRUE,
				'sending_background' => $can_try_send,
				'pdf_reused' => $reused,
				'queue_id' => $queue_id,
				'phone' => $phone,
				'download_url' => site_url('Order/order_pdf_download/'.$trnno),
				'filename' => $filename,
				'message' => $fail_msg,
				'detail' => $bridge_detail,
				'caption' => $caption,
			));

			// Browser gets response first; WhatsApp send continues in background.
			if (function_exists('session_write_close'))
			{
				@session_write_close();
			}
			$finished = FALSE;
			if (function_exists('fastcgi_finish_request'))
			{
				$finished = (bool) @fastcgi_finish_request();
			}
			if ( ! $finished)
			{
				if (function_exists('ob_flush'))
				{
					@ob_flush();
				}
				@flush();
			}

			ignore_user_abort(TRUE);
			@set_time_limit(120);

			// Prefer in-process send after flush (fastest). Else CLI worker for this queue id.
			if ($finished && $can_try_send)
			{
				$st = $this->whatsapp_bridge->status();
				if ( ! empty($st['ok']) && ! empty($st['ready']))
				{
					$this->notification_service->dispatch_queued_id($queue_id);
				}
				else
				{
					$this->_kick_queue_dispatch($queue_id);
				}
			}
			else
			{
				$this->_kick_queue_dispatch($queue_id);
			}
			$this->_kick_notification_cron();
		}
		catch (Throwable $e)
		{
			if (ob_get_level() > 0)
			{
				ob_end_clean();
			}
			$detail = $e->getMessage();
			log_message('error', 'order_whatsapp_pdf: '.$detail.' @ '.$e->getFile().':'.$e->getLine());
			$hint = 'Could not generate PDF. Please try again.';
			if (stripos($detail, 'autoload') !== FALSE || stripos($detail, 'Composer') !== FALSE)
			{
				$hint = 'PDF library missing — server pe composer install chahiye.';
			}
			elseif (stripos($detail, 'memory') !== FALSE || stripos($detail, 'Allowed memory') !== FALSE)
			{
				$hint = 'PDF memory full — photo hata kar dobara try karein.';
			}
			elseif (stripos($detail, 'font') !== FALSE || stripos($detail, 'TTF') !== FALSE)
			{
				$hint = 'PDF font error — application/fonts check karein.';
			}
			elseif (stripos($detail, 'image') !== FALSE || stripos($detail, 'Unable to find') !== FALSE)
			{
				$hint = 'PDF image error — broken photo/logo. Dobara try karein.';
			}
			echo json_encode(array(
				'success' => FALSE,
				'message' => $hint,
				'detail' => $detail,
			));
		}
	}

	/**
	 * Background-send one queue row (this order PDF) without blocking the browser.
	 */
	private function _kick_queue_dispatch($queue_id)
	{
		$queue_id = (int) $queue_id;
		if ($queue_id < 1)
		{
			return;
		}

		$secret = function_exists('dz_env') ? trim((string) dz_env('CRON_HTTP_SECRET', '')) : '';
		if ($secret !== '')
		{
			$url = site_url('cron/dispatch_one/'.$queue_id).'?secret='.rawurlencode($secret);
			$ch = curl_init($url);
			if ($ch !== FALSE)
			{
				curl_setopt($ch, CURLOPT_RETURNTRANSFER, TRUE);
				curl_setopt($ch, CURLOPT_TIMEOUT, 1);
				curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 1);
				@curl_exec($ch);
				@curl_close($ch);
			}
		}

		$php = defined('PHP_BINARY') && PHP_BINARY !== '' ? PHP_BINARY : 'php';
		$cmd = 'cd '.escapeshellarg(FCPATH)
			.' && '.escapeshellarg($php).' index.php cron dispatch_one '.$queue_id
			.' > /dev/null 2>&1 &';
		@shell_exec($cmd);
	}

	/**
	 * Best-effort background drain so queued WhatsApp items leave quickly.
	 */
	private function _kick_notification_cron()
	{
		$secret = function_exists('dz_env') ? trim((string) dz_env('CRON_HTTP_SECRET', '')) : '';
		if ($secret !== '')
		{
			$url = site_url('cron/process_notifications/15').'?secret='.rawurlencode($secret);
			$ch = curl_init($url);
			if ($ch !== FALSE)
			{
				curl_setopt($ch, CURLOPT_RETURNTRANSFER, TRUE);
				curl_setopt($ch, CURLOPT_TIMEOUT, 1);
				curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 1);
				@curl_exec($ch);
				@curl_close($ch);
			}
		}

		// Local CLI drain when HTTP cron secret is not configured.
		$php = defined('PHP_BINARY') && PHP_BINARY !== '' ? PHP_BINARY : 'php';
		$cmd = 'cd '.escapeshellarg(FCPATH)
			.' && '.escapeshellarg($php).' index.php cron process_notifications 15'
			.' > /dev/null 2>&1 &';
		@shell_exec($cmd);
	}

	/**
	 * CLI: regenerate WhatsApp PDF for an order (visual QA / ops).
	 *   php index.php order regen_pdf_cli 33128
	 */
	public function regen_pdf_cli($trnno = 0)
	{
		if ( ! is_cli())
		{
			show_404();
			return;
		}
		$trnno = (int) $trnno;
		if ($trnno < 1)
		{
			echo "Usage: php index.php order regen_pdf_cli <trnno>\n";
			return;
		}
		try
		{
			$dir = FCPATH.'uploads/orders/';
			if ( ! is_dir($dir))
			{
				mkdir($dir, 0755, TRUE);
			}
			$customer_name = $this->_get_order_customer_name($trnno);
			$filename = $this->_order_whatsapp_pdf_filename($trnno, $customer_name);
			$filepath = $dir.$filename;
			$alias = $dir.'order_'.$trnno.'.pdf';
			$made = $this->_generate_order_pdf_chromium($trnno, $filepath);
			if ( ! $made)
			{
				$this->_load_composer_autoload();
				ob_start();
				$html = $this->_generate_order_pdf_html($trnno);
				ob_end_clean();
				if ($html === '')
				{
					echo "Order not found: {$trnno}\n";
					return;
				}
				$tempDir = $this->_resolve_mpdf_temp_dir();
				if ($tempDir === '')
				{
					echo "ERROR: no writable mPDF temp dir\n";
					return;
				}
				$mpdf = $this->_create_order_mpdf($tempDir);
				$mpdf->WriteHTML($html);
				$mpdf->Output($filepath, \Mpdf\Output\Destination::FILE);
				echo "Engine: mPDF fallback\n";
			}
			else
			{
				echo "Engine: Chromium (classic Order Print)\n";
			}
			@copy($filepath, $alias);
			@file_put_contents($dir.'.pdf_layout_v9', '9');
			echo "Wrote {$filepath}\n";
			echo "Alias {$alias}\n";
		}
		catch (Exception $e)
		{
			echo 'ERROR: '.$e->getMessage()."\n";
		}
	}

	public function order_pdf_download($trnno = 0)
	{
		$this->load->library('session');
		if ( ! $this->session->userdata('user'))
		{
			show_error('Unauthorized', 401);
		}

		$trnno = (int) $trnno;
		if ($trnno <= 0)
		{
			$trnno = (int) $this->uri->segment(3);
		}
		if ($trnno <= 0)
		{
			show_error('Invalid order number.', 400);
		}

		$filepath = FCPATH.'uploads/orders/order_'.$trnno.'.pdf';
		$nice = '';
		$matches = glob(FCPATH.'uploads/orders/DarziBaba_Order_'.$trnno.'*.pdf');
		if (is_array($matches) && ! empty($matches))
		{
			$nice = $matches[0];
		}
		if ( ! is_file($filepath) && $nice !== '' && is_file($nice))
		{
			$filepath = $nice;
		}
		if ( ! is_file($filepath))
		{
			show_error('PDF not found. Click WhatsApp on the order print page first.', 404);
		}

		while (ob_get_level() > 0)
		{
			ob_end_clean();
		}

		$filename = ($nice !== '' && is_file($nice)) ? basename($nice) : ('DarziBaba_Order_'.$trnno.'.pdf');
		$inline = ($this->input->get('inline') === '1');
		header('Content-Type: application/pdf');
		header('Content-Disposition: '.($inline ? 'inline' : 'attachment').'; filename="'.$filename.'"');
		header('Content-Length: '.filesize($filepath));
		readfile($filepath);
		exit;
	}

	/**
	 * Index Page for this controller.
	 *
	 * Maps to the following URL
	 * 		http://example.com/index.php/welcome
	 *	- or -
	 * 		http://example.com/index.php/welcome/index
	 *	- or -
	 * Since this controller is set as the default controller in
	 * config/routes.php, it's displayed at http://example.com/
	 *
	 * So any other public methods not prefixed with an underscore will
	 * map to /index.php/welcome/<method_name>
	 * @see https://codeigniter.com/user_guide/general/urls.html
	 */
	 
	 
	 
	 
	private function _log_order_action($trnno, $action)
	{
		$trnno = (int) $trnno;
		if ($trnno <= 0)
		{
			return;
		}
		$user = (string) $this->session->userdata('user');
		$ip = '';
		if ($this->input)
		{
			$ip = (string) $this->input->ip_address();
			// Cloudflare / proxy real client IP when present.
			$xff = (string) $this->input->server('HTTP_CF_CONNECTING_IP');
			if ($xff === '')
			{
				$xff = (string) $this->input->server('HTTP_X_FORWARDED_FOR');
			}
			if ($xff !== '')
			{
				$parts = preg_split('/\s*,\s*/', $xff);
				if ( ! empty($parts[0]))
				{
					$ip = $parts[0];
				}
			}
		}
		$ua = $this->input ? (string) $this->input->user_agent() : '';
		$this->order_query->log_order_action($trnno, $action, $user, $ip, $ua);
	}

	public function Order_deactive()
	{
		$this->load->helper('url');
		$this->load->library('session');
		if ( ! $this->session->userdata('user'))
		{
			redirect('Login');
			return;
		}

		$trnno = (int) $this->uri->segment(3);
		if ($trnno > 0)
		{
			$this->order_query->deactivate_order($trnno);
			$this->_log_order_action($trnno, 'deactivate');
			$this->session->set_flashdata('success_msg', t('app_order_deactivated'));
		}
		if (isset($this->dashboard_data) && is_object($this->dashboard_data))
		{
			$this->dashboard_data->clear_dashboard_summary_cache();
		}
		redirect('Order/order_view_det?order_status=deactivated');
	}

	public function Order_active()
	{
		$this->load->helper('url');
		$this->load->library('session');
		if ( ! $this->session->userdata('user'))
		{
			redirect('Login');
			return;
		}

		$trnno = (int) $this->uri->segment(3);
		if ($trnno > 0)
		{
			$this->order_query->reactivate_order($trnno);
			$this->_log_order_action($trnno, 'reactivate');
			$this->session->set_flashdata('success_msg', t('app_order_reactivated'));
		}
		if (isset($this->dashboard_data) && is_object($this->dashboard_data))
		{
			$this->dashboard_data->clear_dashboard_summary_cache();
		}
		redirect('Order/order_view_det?order_status=active');
	}
	
	
	public function Order_delete()
	{	
	// $this->load->view('Order');
	 $this->load->model("insert");
	 $this->load->helper('url'); 
	 $last = $this->uri->segment(3);
	 $this->db->query("delete  from order_mst where trnno='".$last."'");
	 $this->db->query("delete  from order_dtl where order_trnno='".$last."'");
	// row_delete
	redirect('Order/order_view_det'); 
	 
	if(!$this->session->userdata('user')){
		redirect('Login'); 
	}	

		
	}
	public function Order_add()
	{
	 error_reporting(E_ALL ^ (E_NOTICE | E_WARNING));
		$this->load->helper('url'); 
		$this->load->library('session');
	//	$this->load->library('form_validation');
	//  $data["store"]= $this->master_data->get_dat(array('branch_codi'));
	$data['order_submit_token'] = $this->order_submit_token();
	$data['staff_employees'] = $this->employee_query->get_staff_employees();
 	$this->load->view('Order', $data);
	if(!$this->session->userdata('user')){
		redirect('Login'); 
	}	

		
	}
		public function Order_Print()
	{
		error_reporting(E_ALL ^ (E_NOTICE | E_WARNING));
		$this->load->helper('url'); 
		$this->load->library('session');
		if ( ! $this->session->userdata('user'))
		{
			redirect('Login');
			return;
		}
		$trnno = (int) $this->master_data->get_max_id('trnno', 'order_mst');
		$this->_render_order_print_slips($trnno);
	}
	
	
	
	
	public function print_blank()
	{
		error_reporting(E_ALL ^ (E_NOTICE | E_WARNING));
		$this->load->helper('url');
		$this->load->library('session');
		if ( ! $this->session->userdata('user'))
		{
			redirect('Login');
			return;
		}

		$mode = strtolower(trim((string) $this->input->get('mode', TRUE)));
		$data['business_config'] = $this->business_config();
		$data['print_mode'] = ($mode === 'letterhead') ? 'letterhead' : 'blank';
		$this->load->view('print_blank', $data);
	}
	
			
	
	
			public function Order_Print_det()
	{
		 error_reporting(E_ALL ^ (E_NOTICE | E_WARNING));
		$this->load->helper('url'); 
		$this->load->library('session');
		if ( ! $this->session->userdata('user'))
		{
			redirect('Login');
			return;
		}

		$trnno = (int) $this->uri->segment(3);
		$this->_render_order_print_slips($trnno);
	}
	
	public function Order_edit()
	{
		error_reporting(E_ALL ^ (E_NOTICE | E_WARNING));
		$this->load->helper('url');
		$this->load->library('session');
		if ( ! $this->session->userdata('user'))
		{
			redirect('Login');
			return;
		}

		$trnno = (int) $this->uri->segment(3);
		if ($trnno < 1)
		{
			show_error('Invalid order number.', 400);
			return;
		}
		$this->load->model('Order_predefined_model');

		$data3 = array();
		$data3['suit'] = $this->master_data->get_dat(array('suit'));
		if ( ! is_array($data3['suit']))
		{
			$data3['suit'] = array();
		}
		$data3['order_predefined_by_row'] = $this->Order_predefined_model->get_grouped_active();
		$data3['Measurement_data'] = $this->order_query->get_order_mst('order_mst.trnno = '.$trnno);
		if ( ! is_array($data3['Measurement_data']))
		{
			$data3['Measurement_data'] = array();
		}
		$data3['order_mst'] = ! empty($data3['Measurement_data'][0]) ? $data3['Measurement_data'][0] : NULL;
		$data3['order_data'] = $this->master_data->get_dat_where('order_dtl', 'order_dtl.order_trnno = '.$trnno);
		if ( ! is_array($data3['order_data']))
		{
			$data3['order_data'] = array();
		}
		$data3['edit_trnno'] = $trnno;

		header('Content-Type: text/html; charset=UTF-8');
		$this->load->view('order_edit', $data3);
	}
	
		public function order_table()
	{
	 	error_reporting(E_ALL ^ (E_NOTICE | E_WARNING));
		$this->load->helper('url'); 
		$this->load->library('session');
	//	$this->load->library('form_validation');
		$this->load->model('Order_predefined_model');
		 $data["suit"]= $this->master_data->get_dat(array('suit'), TRUE);
		$data['order_predefined_by_row'] = $this->Order_predefined_model->get_grouped_active();
	// $data["measurement"]= $this->order_query->measurement();
	// $data["customer_name"]= $this->order_query->get_customer($this->uri->segment(4));
		header('Content-Type: text/html; charset=UTF-8');
 	$this->load->view('order_table',$data);
	if(!$this->session->userdata('user')){
		redirect('Login'); 
	}	

		
	}

	/**
	 * AJAX: early booking-limit check (qty / return date) before suit lines load.
	 */
	public function booking_limit_check()
	{
		$this->load->library('session');
		header('Content-Type: application/json; charset=UTF-8');
		if ( ! $this->session->userdata('user'))
		{
			echo json_encode(array('ok' => FALSE, 'error' => 'session'));
			return;
		}

		$return_date = $this->input->post('return_date', TRUE);
		$qty = (int) $this->input->post('qty');
		$exclude = (int) $this->input->post('exclude_order');

		$this->load->model('Booking_limit_model');
		$check = $this->Booking_limit_model->check_can_book($return_date, $qty, $exclude);
		if (empty($check['ok']))
		{
			$check['ok'] = FALSE;
			$check['return_date'] = date('Y-m-d', strtotime((string) $return_date));
		}
		echo json_encode($check);
	}
	
	public function order_issue()
	{
		error_reporting(E_ALL ^ (E_NOTICE | E_WARNING));
		$this->load->helper('url');
		$this->load->library('session');
		if ( ! $this->session->userdata('user'))
		{
			redirect('Login');
		}
		// Never serve a stale Ready list after a delivery (SW / browser cache).
		$this->output->set_header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
		$this->output->set_header('Pragma: no-cache');
		$this->output->set_header('Expires: 0');
		$ready_filters = $this->_ready_deliver_filters_from_request();
		if ($this->order_query->has_order_status_detail_filters($ready_filters))
		{
			$this->session->set_userdata('ready_deliver_filters', $ready_filters);
		}
		$data['ready_filters'] = $ready_filters;
		if ($this->uri->segment(3) === 'D')
		{
			$this->session->unset_userdata('ready_deliver_filters');
			$data['order_det'] = array();
		}
		else
		{
			$data['order_det'] = $this->order_query->get_order_ready_deliver($ready_filters);
		}
		if (empty($data['order_det']))
		{
			$data['order_det'] = array();
		}
		$this->load->view('order_issue', $data);
	}

	public function ready_return_stitching($transfer_id = 0)
	{
		error_reporting(E_ALL ^ (E_NOTICE | E_WARNING));
		$this->load->helper('url');
		$this->load->library('session');
		if ( ! $this->session->userdata('user'))
		{
			redirect('Login');
		}

		$transfer_id = (int) $transfer_id;
		if ($transfer_id < 1)
		{
			$transfer_id = (int) $this->uri->segment(3);
		}
		$ok = $this->order_query->return_ready_line_to_stitching($transfer_id);

		if ($ok)
		{
			$this->session->set_flashdata('ready_return_msg', t('order_return_stitching_success'));
		}
		else
		{
			$this->session->set_flashdata('ready_return_msg', t('order_return_stitching_failed'));
		}

		$ready_filters = $this->_ready_deliver_filters_from_request();
		if ($this->order_query->has_order_status_detail_filters($ready_filters))
		{
			$this->session->set_userdata('ready_deliver_filters', $ready_filters);
		}
		else
		{
			$saved_filters = $this->session->userdata('ready_deliver_filters');
			if (is_array($saved_filters))
			{
				$ready_filters = $saved_filters;
			}
		}

		$redirect_url = site_url('Order/order_issue');
		$redirect_params = $this->_ready_deliver_filter_query_params($ready_filters);
		if ( ! empty($redirect_params))
		{
			$redirect_url .= '?'.http_build_query($redirect_params);
		}
		redirect($redirect_url);
	}

	public function ready_return_order_stitching($order_id = 0)
	{
		error_reporting(E_ALL ^ (E_NOTICE | E_WARNING));
		$this->load->helper('url');
		$this->load->library('session');
		if ( ! $this->session->userdata('user'))
		{
			redirect('Login');
		}

		$order_id = (int) $order_id;
		if ($order_id < 1)
		{
			$order_id = (int) $this->uri->segment(3);
		}
		$updated = $this->order_query->return_ready_order_to_stitching($order_id);

		if ($updated > 0)
		{
			$this->session->set_flashdata('ready_return_msg', t('order_return_stitching_success'));
		}
		else
		{
			$this->session->set_flashdata('ready_return_msg', t('order_return_stitching_failed'));
		}

		$ready_filters = $this->_ready_deliver_filters_from_request();
		if ($this->order_query->has_order_status_detail_filters($ready_filters))
		{
			$this->session->set_userdata('ready_deliver_filters', $ready_filters);
		}
		else
		{
			$saved_filters = $this->session->userdata('ready_deliver_filters');
			if (is_array($saved_filters))
			{
				$ready_filters = $saved_filters;
			}
		}

		$redirect_url = site_url('Order/order_issue');
		$redirect_params = $this->_ready_deliver_filter_query_params($ready_filters);
		if ( ! empty($redirect_params))
		{
			$redirect_url .= '?'.http_build_query($redirect_params);
		}
		redirect($redirect_url);
	}

	protected function _ready_deliver_filters_from_request()
	{
		$ready_filters = array(
			'customer_name' => trim((string) $this->input->get('customer_name', TRUE)),
			'order_no' => trim((string) $this->input->get('order_no', TRUE)),
			'naap_no' => trim((string) $this->input->get('naap_no', TRUE)),
			'mobile_no' => trim((string) $this->input->get('mobile_no', TRUE)),
			'dt_q' => trim((string) $this->input->get('dt_q', TRUE)),
			'return_from' => trim((string) $this->input->get('return_from', TRUE)),
			'return_to' => trim((string) $this->input->get('return_to', TRUE)),
			// Order From/To removed from Ready UI — never apply entry-date range here.
			'order_from' => '',
			'order_to' => '',
			'stage' => '',
		);
		if ($ready_filters['return_from'] === '' && $this->input->get('fromdate', TRUE) !== NULL)
		{
			$ready_filters['return_from'] = trim((string) $this->input->get('fromdate', TRUE));
		}
		if ($ready_filters['return_to'] === '' && $this->input->get('todate', TRUE) !== NULL)
		{
			$ready_filters['return_to'] = trim((string) $this->input->get('todate', TRUE));
		}
		// Match Order Status: identity lookups ignore leftover date windows.
		$has_lookup = ($ready_filters['order_no'] !== ''
			|| $ready_filters['naap_no'] !== ''
			|| $ready_filters['mobile_no'] !== ''
			|| $ready_filters['dt_q'] !== '');
		if ($has_lookup)
		{
			$ready_filters['return_from'] = '';
			$ready_filters['return_to'] = '';
		}
		return $ready_filters;
	}

	protected function _ready_deliver_filter_query_params($filters)
	{
		$params = array();
		$filter_keys = array('customer_name', 'order_no', 'naap_no', 'mobile_no', 'dt_q', 'return_from', 'return_to');
		if ( ! is_array($filters))
		{
			return $params;
		}
		foreach ($filter_keys as $key)
		{
			if (isset($filters[$key]) && trim((string) $filters[$key]) !== '')
			{
				$params[$key] = trim((string) $filters[$key]);
			}
		}
		return $params;
	}

	 	public function order_deliverd()
	{
	 error_reporting(E_ALL ^ (E_NOTICE | E_WARNING));
		$this->load->helper('url'); 
		$this->load->library('session');
			$where = $this->uri->segment(3);

				 	$data["order_single_data"]= $this->order_query->get_order_det_single($where);
				 	$data["Measurement_data"]= $this->order_query->get_order_det_single($where);
				 	// De-duplicated: delivery writes both dmst.PAID and cash for the same payment.
				 	$received_payments = (float) $this->order_query->get_order_amount_received($where);
				 	$data["TOTRECED"]= $received_payments;
				 	$data["TOTCASHRECEVIED"]= 0;
				 	 $data["style"]= $this->master_data->get_dat(array('style'));
				 	 $data["embroidery"]= $this->master_data->get_dat(array('embroidery'));
				 	 $data["suit"]= $this->master_data->get_dat(array('suit'));
				 	 $data["employee"]= $this->master_data->get_dat(array('employee'));
				     $data["embroidery"]= $this->master_data->get_dat(array('embroidery'));
					
 	$this->load->view('order_deliverd',$data);
	if(!$this->session->userdata('user')){
		redirect('Login'); 
	}	
	}

	/**
	 * JSON financial + ready-suit summary for Order Status Deliver dialog.
	 */
	public function delivery_summary_json()
	{
		$this->load->library('session');
		@ini_set('display_errors', '0');
		while (ob_get_level() > 0)
		{
			@ob_end_clean();
		}
		header('Content-Type: application/json; charset=UTF-8');

		if ( ! $this->session->userdata('user'))
		{
			echo json_encode(array('success' => FALSE, 'message' => 'session_expired'));
			return;
		}

		$order_id = (int) $this->input->get_post('order_id', TRUE);
		if ($order_id <= 0)
		{
			$order_id = (int) $this->uri->segment(3);
		}
		if ($order_id <= 0)
		{
			echo json_encode(array('success' => FALSE, 'message' => 'invalid_order'));
			return;
		}

		try
		{
			$summary = $this->order_query->get_order_delivery_summary($order_id);
			if (empty($summary['ok']))
			{
				echo json_encode(array(
					'success' => FALSE,
					'message' => isset($summary['message']) ? $summary['message'] : 'not_found',
				));
				return;
			}

			echo json_encode(array(
				'success' => TRUE,
				'data' => $summary,
				'deliver_url' => site_url('Order/process_del/'.$order_id),
				'full_page_url' => site_url('Order/order_deliverd/'.$order_id),
			), JSON_UNESCAPED_UNICODE);
		}
		catch (Throwable $e)
		{
			log_message('error', 'delivery_summary_json: '.$e->getMessage());
			echo json_encode(array(
				'success' => FALSE,
				'message' => 'Could not load payment details.',
			));
		}
	}
	
	
	
		public function order_cal()
	{
		error_reporting(E_ALL ^ (E_NOTICE | E_WARNING));
		$this->load->helper('url'); 
		$this->load->library('session');
	//	$this->load->library('form_validation');
	  $data["style"]= $this->master_data->get_dat(array('style'), TRUE);
	  $data["embroidery"]= $this->master_data->get_dat(array('embroidery'), TRUE);
	  $data["suit"]= $this->master_data->get_dat(array('suit'), TRUE);
	 	
	// $data["measurement"]= $this->order_query->measurement();
	// $data["customer_name"]= $this->order_query->get_customer($this->uri->segment(4));
	$this->load->view('order_rate',$data);
	if(!$this->session->userdata('user')){
		redirect('Login'); 
	}	

		
	}
	
	
	
		public function order_cam()
	{
		error_reporting(E_ALL ^ (E_NOTICE | E_WARNING));
		$this->load->helper('url'); 
		$this->load->library('session');
	//	$this->load->library('form_validation');
	//   $data["style"]= $this->master_data->get_dat(array('style'));
	 	
	// $data["measurement"]= $this->order_query->measurement();
	// $data["customer_name"]= $this->order_query->get_customer($this->uri->segment(4));
 	$this->load->view('order_cam');
	if(!$this->session->userdata('user')){
		redirect('Login'); 
	}	

		
	}
	    public function saveImage()
	{
		$this->load->library('session');
		if ( ! $this->session->userdata('user'))
		{
			show_error('Unauthorized', 401);
			return;
		}

		$image = trim((string) $this->input->post('image'));
		if ($image === '')
		{
			show_error('No image data supplied.', 400);
			return;
		}

		$ext = 'jpg';
		if (preg_match('/^data:image\/(\w+);base64,/', $image, $matches))
		{
			$mimeExt = strtolower($matches[1]);
			$ext = ($mimeExt === 'jpeg') ? 'jpg' : $mimeExt;
			$image = substr($image, strpos($image, ',') + 1);
		}

		$binary = base64_decode($image, TRUE);
		if ($binary === FALSE || strlen($binary) > 5242880)
		{
			show_error('Invalid image upload.', 400);
			return;
		}

		if (@getimagesizefromstring($binary) === FALSE)
		{
			show_error('Invalid image upload.', 400);
			return;
		}

		$dir = FCPATH.'uploads/captures/';
		if ( ! is_dir($dir))
		{
			mkdir($dir, 0755, TRUE);
		}

		$filename = 'capture_'.date('Ymd_His').'_'.bin2hex(random_bytes(4)).'.'.$ext;
		if (file_put_contents($dir.$filename, $binary) === FALSE)
		{
			show_error('Could not save image.', 500);
			return;
		}

		$this->output
			->set_content_type('application/json')
			->set_output(json_encode(array('ok' => TRUE, 'file' => $filename)));
	}
				public function order_add2()
	{
		
		error_reporting(E_ALL ^ (E_NOTICE | E_WARNING));
		$this->load->helper('url'); 
		$this->load->library('session');
	//	$this->load->library('form_validation');
	   $data["style"]= $this->master_data->get_dat(array('style'));
	  
	 
	 	
	// $data["measurement"]= $this->order_query->measurement();
	  $data["customer_name"]= $this->order_query->get_customer($this->uri->segment(4));
	  $where = 'customer.code  = '.$this->uri->segment(3);
	 	//$last = $this->order_query->measurement($where);;
	//$where = 'measurement.code  = '.$this->uri->segment(4);

				 	$data["Measurement_data"]= $this->order_query->measurement($where);
 	
	 $data["last_id"] = $this->master_data->get_max_id('trnno','order_mst');
 	$this->load->view('Order1',$data);
	if(!$this->session->userdata('user')){
		redirect('Login'); 
	}	

		
	}
 
	
			public function order_add1()
	{
		
		error_reporting(E_ALL ^ (E_NOTICE | E_WARNING));
		$this->load->helper('url'); 
		$this->load->library('session');
		if (!$this->session->userdata('user'))
		{
			redirect('Login');
			return;
		}
	   $data["style"]= $this->master_data->get_dat(array('style'));

		$customer_code = (int) $this->uri->segment(3);
		// Ignore non-numeric junk segments (e.g. relative "offline-app.html" requests).
		$measurement_seg = (string) $this->uri->segment(4);
		$measurement_code = ctype_digit($measurement_seg) ? (int) $measurement_seg : 0;
		if ($customer_code < 1 && $measurement_code < 1)
		{
			redirect('Customer');
			return;
		}
		if ($measurement_seg !== '' && ! ctype_digit($measurement_seg))
		{
			// Soft bounce relative asset/offline probes away from regenerating the form.
			redirect('Order/order_add1/'.$customer_code.($measurement_code > 0 ? '/'.$measurement_code : ''));
			return;
		}

		$meas_rows = $this->customer_query->get_measurements_for_order($customer_code, $measurement_code);
		if (count($meas_rows) < 1)
		{
			if ($customer_code > 0)
			{
				$this->session->set_flashdata('customer_notice', 'Add measurement (Naap) before creating an order.');
				redirect('Measurement/measurement_add/'.$customer_code.'?return=order');
				return;
			}
			redirect('Customer');
			return;
		}
		if ($customer_code < 1)
		{
			$customer_code = (int) $meas_rows[0]->Customerno;
		}

		$data['measurement_row'] = $meas_rows[0];
		$data['Measurement_data'] = $meas_rows;
		$data['customer_name'] = $this->order_query->get_customer($customer_code > 0 ? $customer_code : (int) $meas_rows[0]->Customerno);
 	
	 $data["last_id"] = $this->master_data->get_max_id('trnno','order_mst');
	 $data['staff_employees'] = $this->employee_query->get_staff_employees();
	 $data['order_submit_token'] = $this->order_submit_token();
	 $data['customer_context'] = $this->_order_form_customer_context($customer_code > 0 ? $customer_code : (int) $meas_rows[0]->Customerno);
 	$this->load->view('Order',$data);
	}
 
	
		public function order_view()
	{
		 error_reporting(E_ALL ^ (E_NOTICE | E_WARNING));
		$this->load->helper('url'); 
		$this->load->library('session');
	//	$this->load->library('form_validation');
	   $data["style"]= $this->master_data->get_dat(array('style'));
	 	
	// $data["measurement"]= $this->order_query->measurement();
	  $data["customer_name"]= $this->order_query->get_customer($this->uri->segment(3));
		$last = $this->uri->segment(3);
		if($last == '')
		{
	 	$last = $this->master_data->get_max_id('code','Measurement');
		}
			$where = 'measurement.code  = '.$last;

					$data["Measurement_data"]= $this->order_query->measurement($where);
	 
	 $data["last_id"] = $this->master_data->get_max_id('trnno','order_mst');
	 $data['staff_employees'] = $this->employee_query->get_staff_employees();
	 $data['order_submit_token'] = $this->order_submit_token();
	 $ctx_customer = 0;
	 if (!empty($data['Measurement_data']) && is_array($data['Measurement_data']) && isset($data['Measurement_data'][0]->Customerno))
	 {
	 	$ctx_customer = (int) $data['Measurement_data'][0]->Customerno;
	 }
	 $data['customer_context'] = $this->_order_form_customer_context($ctx_customer);
 	$this->load->view('Order',$data);
	if(!$this->session->userdata('user')){
		redirect('Login'); 
	}	

		
	}
	 
	 
		public function order_view_det()
	{
		 error_reporting(E_ALL ^ (E_NOTICE | E_WARNING));
		$this->load->helper('url'); 
		$this->load->library('session');
		if ( ! $this->session->userdata('user'))
		{
			redirect('Login');
		}
	   $detail_filters = array(
		   'customer_name' => trim((string) ($this->input->post('customer_name', TRUE) !== NULL ? $this->input->post('customer_name', TRUE) : $this->input->get('customer_name', TRUE))),
		   'order_no' => trim((string) ($this->input->post('order_no', TRUE) !== NULL ? $this->input->post('order_no', TRUE) : $this->input->get('order_no', TRUE))),
		   'naap_no' => trim((string) ($this->input->post('naap_no', TRUE) !== NULL ? $this->input->post('naap_no', TRUE) : $this->input->get('naap_no', TRUE))),
		   'mobile_no' => trim((string) ($this->input->post('mobile_no', TRUE) !== NULL ? $this->input->post('mobile_no', TRUE) : $this->input->get('mobile_no', TRUE))),
		   'dt_q' => trim((string) ($this->input->post('dt_q', TRUE) !== NULL ? $this->input->post('dt_q', TRUE) : $this->input->get('dt_q', TRUE))),
		   'return_from' => trim((string) ($this->input->post('return_from', TRUE) !== NULL ? $this->input->post('return_from', TRUE) : $this->input->get('return_from', TRUE))),
		   'return_to' => trim((string) ($this->input->post('return_to', TRUE) !== NULL ? $this->input->post('return_to', TRUE) : $this->input->get('return_to', TRUE))),
		   'order_from' => trim((string) ($this->input->post('order_from', TRUE) !== NULL ? $this->input->post('order_from', TRUE) : $this->input->get('order_from', TRUE))),
		   'order_to' => trim((string) ($this->input->post('order_to', TRUE) !== NULL ? $this->input->post('order_to', TRUE) : $this->input->get('order_to', TRUE))),
		   'row_limit' => trim((string) ($this->input->post('row_limit', TRUE) !== NULL ? $this->input->post('row_limit', TRUE) : $this->input->get('row_limit', TRUE))),
		   'order_status' => trim((string) ($this->input->post('order_status', TRUE) !== NULL ? $this->input->post('order_status', TRUE) : $this->input->get('order_status', TRUE))),
	   );
	   // Universal search: ignore leftover date window so identity lookups always hit.
	   if ($detail_filters['dt_q'] !== ''
		   || $detail_filters['order_no'] !== ''
		   || $detail_filters['naap_no'] !== ''
		   || $detail_filters['mobile_no'] !== '')
	   {
		   $detail_filters['return_from'] = '';
		   $detail_filters['return_to'] = '';
		   $detail_filters['order_from'] = '';
		   $detail_filters['order_to'] = '';
	   }
	   if ($detail_filters['row_limit'] === '')
	   {
		   $detail_filters['row_limit'] = '500';
	   }
	   if ($detail_filters['order_from'] === '' && $this->input->post('fromdate', TRUE) !== NULL)
	   {
		   $detail_filters['order_from'] = trim((string) $this->input->post('fromdate', TRUE));
	   }
	   if ($detail_filters['order_to'] === '' && $this->input->post('todate', TRUE) !== NULL)
	   {
		   $detail_filters['order_to'] = trim((string) $this->input->post('todate', TRUE));
	   }
	   $cust_search = $this->input->post('cust_search', TRUE);
	   if ($cust_search === NULL)
	   {
		   $cust_search = $this->input->get('cust_search', TRUE);
	   }
	   $cust_search = $cust_search !== NULL ? trim((string) $cust_search) : '';
	   if ($detail_filters['customer_name'] === '' && $cust_search !== '')
	   {
		   $detail_filters['customer_name'] = $cust_search;
	   }
	   // Order Detail: never auto-fill Return From/To — user sets dates when needed.
	   $data['detail_filters'] = $detail_filters;
	   $data['cust_search'] = $cust_search;
	   $data['fromdate'] = $detail_filters['order_from'];
	   $data['todate'] = $detail_filters['order_to'];
	    $data['orderdata'] = $this->order_query->get_order_order_Detail($detail_filters);
		if (empty($data['orderdata']))
		{
			$data['orderdata'] = array();
		}
 	$this->load->view('Order_view_report',$data);
	}

	public function customer_order_history()
	{
		error_reporting(E_ALL ^ (E_NOTICE | E_WARNING));
		$this->load->helper('url');
		$this->load->library('session');
		if ( ! $this->session->userdata('user'))
		{
			show_error('Unauthorized', 403);
		}
		$customer_code = (int) $this->input->post('customer_code', TRUE);
		$data['orderdata'] = $this->order_query->get_customer_order_history($customer_code);
		header('Content-Type: text/html; charset=UTF-8');
		$this->load->view('partials/customer_order_history_table', $data);
	}

	public function customer_last_order_lines()
	{
		error_reporting(E_ALL ^ (E_NOTICE | E_WARNING));
		$this->load->library('session');
		header('Content-Type: application/json; charset=UTF-8');
		if ( ! $this->session->userdata('user'))
		{
			echo json_encode(array('ok' => FALSE, 'message' => 'session_expired'));
			return;
		}
		$customer_code = (int) $this->input->post('customer_code', TRUE);
		$result = $this->order_query->get_last_order_lines_for_customer($customer_code);
		echo json_encode($result, JSON_UNESCAPED_UNICODE);
	}

	private function _order_form_customer_context($customer_code)
	{
		return $this->order_query->get_customer_order_context((int) $customer_code);
	}

	public function order_lifecycle_history($order_id = 0)
	{
		error_reporting(E_ALL ^ (E_NOTICE | E_WARNING));
		$this->load->helper('url');
		$this->load->library('session');
		if ( ! $this->session->userdata('user'))
		{
			show_error('Unauthorized', 403);
		}
		$order_id = (int) $order_id;
		if ($order_id < 1)
		{
			$order_id = (int) $this->input->post('order_id', TRUE);
		}
		if ($order_id < 1)
		{
			$order_id = (int) $this->uri->segment(3);
		}
		$this->load->helper('measurement_triple');
		$data['history'] = $this->order_query->get_order_lifecycle_history($order_id);
		header('Content-Type: text/html; charset=UTF-8');
		$this->load->view('partials/order_lifecycle_history', $data);
	}
	 
 public function order_line_delete()  
		{ 
		 
		error_reporting(E_ALL ^ (E_NOTICE | E_WARNING));
		$this->load->helper('url'); 
		$this->load->library('session');
	//	 $this->form_validation->set_rules('Name', 'Text Field One', 'required');
        
	 	$this->load->model("insert");
		//$data = array(
			//	'qty' => $this->input->post('Quantity') - 1,
				//'total' => $this->input->post('total_amount') - $this->input->post('itotal1'),
				 
				 
	 
  
//);
		//	$this->db->query("delete  from order_dtl where trnno='".$this->uri->segment(4)."'");
			$this->db->query("delete  from transfer_mst where sr='".$this->uri->segment(4)."' and order_id='".$this->uri->segment(3)."'");
			// 	$where = "trnno = ".$this->uri->segment(3)."";//.' and sr = '.$ordersr;
					//$where = 'trnno = 191';
			 //		$this->db->where($where);
			 	//	$this->db->update('order_mst', $data);
					redirect('Order/Order_edit/'.$this->uri->segment(3).'');
				 
		}	
		
public function process()  
		{ 
		
	 
		 error_reporting(E_ALL ^ (E_NOTICE | E_WARNING));
		$this->load->helper('url'); 
		$this->load->library('session');
	//	 $this->form_validation->set_rules('Name', 'Text Field One', 'required');
	 	$this->load->model("insert");
		if (!$this->is_valid_order_submit_token())
		{
			// Stale / double-click submit — NOT "this customer already has an order".
			// Return to a fresh form with a new token so they can save again.
			$this->session->set_flashdata('suss', 'duplicate');
			$naap = (int) $this->input->post('Naapno');
			$cust = (int) $this->input->post('Customerno');
			if ($cust < 1)
			{
				$cust = (int) $this->input->post('customer_NO');
			}
			if ($cust > 0 && $naap > 0)
			{
				redirect('Order/order_add1/'.$cust.'/'.$naap);
				return;
			}
			if ($naap > 0)
			{
				redirect('Order/order_view/'.$naap);
				return;
			}
			// Never dump a failed save on Welcome — return to customer search.
			redirect('Welcome/search_customer');
			return;
		}

		$desigtype = $this->input->post('desigtype');
		if ( ! is_array($desigtype) || count($desigtype) < 1)
		{
			$this->session->set_flashdata('suss', 'incomplete');
			$naap = (int) $this->input->post('Naapno');
			redirect($naap > 0 ? 'Order/order_view/'.$naap : 'Welcome');
			return;
		}

		$line_count = count($desigtype);
		for ($i = 0; $i < $line_count; $i++)
		{
			$line_type = trim((string) $this->input->post('desigtype['.$i.']'));
			$line_suit = (int) $this->input->post('suit['.$i.']');
			if ($line_type === '' || $line_suit <= 0)
			{
				$this->session->set_flashdata('suss', 'incomplete');
				$naap = (int) $this->input->post('Naapno');
				redirect($naap > 0 ? 'Order/order_view/'.$naap : 'Welcome');
				return;
			}
		}

		$total_amount = (float) $this->input->post('total_amount');
		$discount = (float) $this->input->post('Discount');
		$advance = (float) $this->input->post('Advance');

		$naap_code = (int) $this->input->post('Naapno');
		$meas_rows = $this->order_query->measurement('measurement.code = '.$naap_code);
		if (empty($meas_rows))
		{
			$this->session->set_flashdata('suss', 'incomplete');
			redirect($naap_code > 0 ? 'Order/order_view/'.$naap_code : 'Welcome');
			return;
		}
		$meas_row = $meas_rows[0];

		$staff_empno = (int) $this->input->post('staff_employee', TRUE);
		if ($staff_empno <= 0 || ! $this->employee_query->is_staff_employee($staff_empno))
		{
			$this->session->set_flashdata('suss', 'incomplete');
			redirect($naap_code > 0 ? 'Order/order_view/'.$naap_code : 'Welcome');
			return;
		}

		$firstDate = date("Y-m-d", strtotime($this->input->post('retrun_Date')));
		$order_qty = $this->input->post('Quantity') !== NULL && $this->input->post('Quantity') !== ''
			? (int) $this->input->post('Quantity')
			: 1;
		if ($order_qty < 1)
		{
			$order_qty = 1;
		}
		if ( ! $this->assert_booking_limit_ok($firstDate, $order_qty, 0))
		{
			redirect($naap_code > 0 ? 'Order/order_view/'.$naap_code : 'Welcome');
			return;
		}
		$image_val = $this->input->post('iamge');
		if ($image_val === NULL || $image_val === FALSE)
		{
			$image_val = '';
		}
		 	$data1 = array(
				'EDATE' => date('Y-m-d'),
				'naap_no' => $naap_code,
				'snap_man_napno' => isset($meas_row->MANNAAPNO) ? $meas_row->MANNAAPNO : '',
				'snap_customer_name' => $this->order_query->measurement_customer_name_from_row($meas_row),
				'snap_customer_code' => isset($meas_row->Customerno) ? (int) $meas_row->Customerno : (isset($meas_row->customer_code) ? (int) $meas_row->customer_code : 0),
				'RDATE' => $firstDate,
				'staff_empno' => $staff_empno,
				'qty' => $order_qty,
				'total' => $total_amount,
				'advance' => $advance,
				'Discount' => $discount,
				'addprice' => $this->input->post('addprice') !== NULL ? $this->input->post('addprice') : 0,
				'image' => (string) $image_val,
				'ostatus' => 0,
		 
  
); 
 
		$this->db->trans_start();
 $res=$this->insert->insert_dat1($data1,'order_mst');
 $order_trnno = $this->db->insert_id();
		$this->order_query->insert_order_measurement_snap($order_trnno, $meas_row);
 
 
 	 	$jmst = array(
				'TRNDATE' => date('Y-m-d'),
				'ACCOUNT' => $this->input->post('customer_NO'),
				'ACCOUNT' => 'CUSTOMER',
				'REMARKS' => $this->input->post('retrun_Date'),
				 
		 
  
); 
 
 	 $res=$this->insert->insert_dat1($jmst,'jmst');	
	$jmst_trnno = $this->db->insert_id();
	$jdtl ['SR'] = $jmst_trnno;
	$jdtl ['NARRATION'] = 'Advance Recevied from Customer agasint Order #'.$order_trnno;
	$jdtl ['DR'] = $advance;
	$jdtl ['CR'] = 0;
	$res=$this->insert->insert_dat1($jdtl,'jdtl');
	$jdtl ['SR'] = $jmst_trnno;
	$jdtl ['NARRATION'] = 'Credit Customer agasint Order';
	$jdtl ['DR'] = 0;
	$jdtl ['CR'] = $total_amount - $discount;
	$res=$this->insert->insert_dat1($jdtl,'jdtl');
  
  

	
for($i=0; $i<$line_count; $i++)
{
	$data = array();
	$data['order_trnno'] = $order_trnno;
	$data['design'] = 0;
	$data['type'] = (string) $this->input->post('desigtype['.$i.']');
	$kolor = $this->input->post('kolorstyle'.$i);
	$data['kolor_style'] = ($kolor === NULL || $kolor === FALSE) ? '' : (string) $kolor;
	$data['ENO'] = 0;
	$line_sno = (int) $this->input->post('suit['.$i.']');
	$data['SNO'] = $line_sno;
	$data['snap_suit_name'] = $this->order_query->get_suit_name_by_sno($line_sno);
	$data['suitrate'] = (float) $this->input->post('ssrate['.$i.']');
	$data['drate'] = 0;
	$data['erate'] = 0;
	$add = $this->input->post('add['.$i.']');
	$data['addprice'] = ($add === NULL || $add === FALSE || $add === '') ? 0 : $add;
	$sp = $this->input->post('spocket['.$i.']');
	$fp = $this->input->post('fpocket['.$i.']');
	$shaw = $this->input->post('shawpocket['.$i.']');
	$data['spocket'] = ($sp === NULL || $sp === FALSE) ? '' : (string) $sp;
	$data['fpocket'] = ($fp === NULL || $fp === FALSE) ? '' : (string) $fp;
	$data['Shawlarpocket'] = ($shaw === NULL || $shaw === FALSE) ? '' : (string) $shaw;
	$remarks = $this->input->post('Remarks['.$i.']');
	$data['order_remarks'] = ($remarks === NULL || $remarks === FALSE) ? '' : (string) $remarks;

	$res = $this->insert->insert_dat1($data, 'order_dtl');
	$order_detail_sr = $this->db->insert_id();

	$data2 = array();
	$data2['EDATE'] = date('Y-m-d');
	$data2['order_id'] = $order_trnno;
	$data2['sr'] = $order_detail_sr;
	$data2['qty'] = 1;
	$data2['dept'] = 'HO';
	$data2['status'] = 'Active';

	$res = $this->insert->insert_dat1($data2, 'transfer_mst');
}

		$this->db->trans_complete();
		if ( ! $this->db->trans_status())
		{
			$this->session->set_flashdata('suss', 'incomplete');
			$naap = (int) $this->input->post('Naapno');
			redirect($naap > 0 ? 'Order/order_view/'.$naap : 'Welcome');
			return;
		}

		$this->dashboard_data->clear_dashboard_summary_cache();

		if ($advance != 0)
		{
			$this->cash_ledger->invalidate_cash_ledger_opening_cache($data1['EDATE']);
		}

		// WhatsApp PDF dialog is manual only (WhatsApp button on print page).
		redirect('Order/Order_Print_det/'.$order_trnno); 
			//	print_r($data);
			//	die;
				
				
				if($res==true)
				{	
					$data['suss'] = 'yes';
				 	
				}
				else
				{
				 //	$this->session->set_flashdata('suss', 'no');
				}
		}
				
public function process_edit()  
		{ 
		 error_reporting(E_ALL ^ (E_NOTICE | E_WARNING));
		$this->load->helper('url'); 
		$this->load->library('session');
	//	 $this->form_validation->set_rules('Name', 'Text Field One', 'required');
	 	$this->load->model("insert");
		$last = (int) $this->uri->segment(3);
		if ($last <= 0)
		{
			redirect('Order/Order_Print');
			return;
		}

		$sr_nos = $this->input->post('sr_no');
		if ( ! is_array($sr_nos) || count($sr_nos) < 1)
		{
			$this->session->set_flashdata('suss', 'incomplete');
			redirect('Order/Order_edit/'.$last);
			return;
		}

		$line_count = count($sr_nos);
		$ssrates = $this->input->post('ssrate');
		$adds = $this->input->post('add');
		$suits = $this->input->post('suit');
		$desigtypes = $this->input->post('desigtype');
		$spockets = $this->input->post('spocket');
		$fpockets = $this->input->post('fpocket');
		$shawpockets = $this->input->post('shawpocket');
		$remarks = $this->input->post('Remarks');
		if ( ! is_array($ssrates)) { $ssrates = array(); }
		if ( ! is_array($adds)) { $adds = array(); }
		if ( ! is_array($suits)) { $suits = array(); }
		if ( ! is_array($desigtypes)) { $desigtypes = array(); }
		if ( ! is_array($spockets)) { $spockets = array(); }
		if ( ! is_array($fpockets)) { $fpockets = array(); }
		if ( ! is_array($shawpockets)) { $shawpockets = array(); }
		if ( ! is_array($remarks)) { $remarks = array(); }

		$order_line_total = 0;
		for ($i = 0; $i < $line_count; $i++)
		{
			$srate = isset($ssrates[$i]) ? (float) str_replace(',', '', (string) $ssrates[$i]) : 0;
			$add = isset($adds[$i]) ? (float) str_replace(',', '', (string) $adds[$i]) : 0;
			$order_line_total += $srate + $add;
		}
		$posted_total = (float) str_replace(',', '', (string) $this->input->post('total_amount'));
		$order_total = $posted_total > 0 ? $posted_total : $order_line_total;

		$firstDate = date("Y-m-d", strtotime($this->input->post('retrun_Date')));
		$current_date = date("Y-m-d", strtotime($this->input->post('current')));
		$order_qty = (int) $this->input->post('Quantity');
		if ($order_qty < 1)
		{
			$order_qty = max(1, $line_count);
		}

		// Booking limit only when edit increases demand (new return date or higher qty).
		// Discount / advance / remarks-only saves must not be blocked if the day is already over limit.
		$existing = $this->db->select('RDATE, qty')
			->from('order_mst')
			->where('trnno', $last)
			->limit(1)
			->get()
			->row();
		$old_rdate = ($existing && ! empty($existing->RDATE))
			? date('Y-m-d', strtotime((string) $existing->RDATE))
			: '';
		$old_qty = ($existing) ? (int) $existing->qty : 0;
		$date_changed = ($old_rdate === '' || $old_rdate !== $firstDate);
		$qty_increased = ($order_qty > $old_qty);
		if ($date_changed || $qty_increased)
		{
			if ( ! $this->assert_booking_limit_ok($firstDate, $order_qty, $last))
			{
				redirect('Order/Order_edit/'.$last);
				return;
			}
		}

		 	$data1 = array(
				'EDATE' => $current_date,
				//'naap_no' => $this->input->post('Naapno'),
				'RDATE' => $firstDate,
				'qty' => $order_qty,
				'total' => $order_total,
				'advance' => (float) str_replace(',', '', (string) $this->input->post('Advance')),
				'Discount' => (float) str_replace(',', '', (string) $this->input->post('Discount')),
				'addprice' => $this->input->post('addprice'),
		 
  
); 
 
 //$res=$this->insert->insert_dat1($data1,'order_mst');
			
			$this->db->where('trnno', $last);

$this->db->update('order_mst', $data1);
		if ((float) $data1['advance'] != 0)
		{
			$this->cash_ledger->invalidate_cash_ledger_opening_cache($current_date);
		}
 
			//	$res=$this->insert->entry_update1('trnno',$last,$data1,'order_mst');
 
 	 	$jmst = array(
				'TRNDATE' => date('Y-m-d'),
				'ACCOUNT' => $this->input->post('customer_NO'),
				'ACCOUNT' => 'CUSTOMER',
				'REMARKS' => $this->input->post('retrun_Date'),
				 
		 
  
); 
 
 /*	 $res=$this->insert->insert_dat1($jmst,'jmst');	
	$jdtl ['SR'] = $this->master_data->get_max_id('TRNNO','jmst');
	$jdtl ['NARRATION'] = 'Advance Recevied from Customer agasint Order #'.$this->master_data->get_max_id('trnno','order_mst');
	$jdtl ['DR'] = $this->input->post('Advance');
	$jdtl ['CR'] = 0;
	$res=$this->insert->insert_dat1($jdtl,'jdtl');
	$jdtl ['SR'] = $this->master_data->get_max_id('TRNNO','jmst');
	8$jdtl ['NARRATION'] = 'Credit Customer agasint Order';
	$jdtl ['DR'] = 0;
	$jdtl ['CR'] = $this->input->post('total_amount') - $this->input->post('Discount');
	$res=$this->insert->insert_dat1($jdtl,'jdtl');
	
  */
  

	//$res=$this->insert->row_delete('trnno',$last,'order_mst');
	// $res=$this->insert->row_delete('order_trnno',$last,'order_dtl');
	// $this->db->query("delete  from order_dtl where order_trnno='".$last."'");
	// $this->db->query("delete  from transfer_mst where order_id='".$last."'");
 
	//$this->db->delete('order_dtl', array('order_trnno' => $last)); 
	//$res=$this->insert->row_delete('order_id',$last,'transfer_mst');
	
for($i=0; $i<$line_count; $i++)
{
	$line_sno = isset($suits[$i]) ? (int) $suits[$i] : 0;
	$line_srate = isset($ssrates[$i]) ? (float) str_replace(',', '', (string) $ssrates[$i]) : 0;
	$data12 = array(
	 'order_trnno' => $last,
	 
    'design'  => 0,
	'type' => isset($desigtypes[$i]) ? $desigtypes[$i] : '',
	'kolor_style' => $this->input->post("kolorstyle".$i.""),
	'ENO' => 0,
	'SNO' => $line_sno,
    'suitrate' => $line_srate,
	'snap_suit_name' => $this->order_query->get_suit_name_by_sno($line_sno),
	'drate' => 0,
	'erate' => 0,
	'addprice' => isset($adds[$i]) ? (float) str_replace(',', '', (string) $adds[$i]) : 0,
	'spocket' => isset($spockets[$i]) ? $spockets[$i] : '',
    'fpocket' => isset($fpockets[$i]) ? $fpockets[$i] : '',
    'Shawlarpocket' => isset($shawpockets[$i]) ? $shawpockets[$i] : '',
	'order_remarks' => isset($remarks[$i]) ? $remarks[$i] : '',
  ); 
 
	$last1 = (int) $sr_nos[$i];
  //$res=$this->insert->insert_dat1($data,'order_dtl');

  			$this->db->where('trnno', $last1);
			$this->db->update('order_dtl', $data12);
				//echo $last;
	//die;
  
	//$res=$this->insert->entry_update1('trnno','31',$data12,'order_dtl');

// print_r( $data);
 //die;
  
  
  
  //$data2 ['EDATE'] = date('Y-m-d');
  //$data2 ['order_id'] = $this->master_data->get_max_id('trnno','order_mst');
  //$data2 ['sr'] = $this->master_data->get_max_id('trnno','order_dtl');
   
  //$data2 ['qty'] = 1;
  //$data2 ['dept'] = 'HO';
 // $data2 ['status'] = 'Active';
  
 // $res=$this->insert->insert_dat1($data2,'transfer_mst');
}
 
		$this->session->set_flashdata('order_edit_saved', $last);
		redirect('Order/Order_Print_det/'.$last);
		return;
		}		

		
 		
		public function process_del()  
		{ 
		 error_reporting(E_ALL ^ (E_NOTICE | E_WARNING));
		$this->load->helper('url'); 
		$this->load->library('session');
	 	$this->load->model("insert");

		// PHP 8+: cast money fields — empty POST strings crash float + string.
		$total_amount = (float) $this->input->post('total_Amount');
		$advance_amt = (float) $this->input->post('Advance');
		$discount_amt = (float) $this->input->post('Discount');
		$paid_now = (float) $this->input->post('Balance');
		if ($paid_now < 0)
		{
			$paid_now = 0;
		}
		$bal = $total_amount - ($advance_amt + $discount_amt + $paid_now);
		if ($bal < 0)
		{
			$bal = 0;
		}

		$udaar = strtoupper(trim((string) $this->input->post('udaar')));
		if ($udaar !== 'YES')
		{
			$udaar = 'NO';
		}
		// Udaar / credit delivery with remaining balance → Pending Payment list.
		$pending_flag = ($udaar === 'YES' && $bal > 0) ? 'YES' : 'NO';

		$paid_date = trim((string) $this->input->post('paid_Date'));
		if ($paid_date === '')
		{
			$paid_date = date('Y-m-d');
		}

			 	$data1 = array(
				'EDATE' => date('Y-m-d'),
				'order_id' => $this->uri->segment(3),
				'PAID' => $paid_now,
				'NPAID_dATE' => $paid_date,
				'customer_id' => $this->input->post('customer_code'),
			 'balance' => $bal,
				'pending' => $pending_flag,
); 
			$narration  = 'Recevied Agaisnt Order '. $this->uri->segment(3);

			$this->db->trans_start();

			$res=$this->insert->insert_dat1($data1,'dmst');
			$last_dmst = (int) $this->db->insert_id();
			if ($last_dmst < 1)
			{
				$this->db->trans_complete();
				$this->session->set_flashdata('suss', 'incomplete');
				redirect('Order/order_issue');
				return;
			}

			// Only book cash when something was actually collected now.
			if ($paid_now > 0)
			{
			$data5 = array(
				'EDATE' => date('Y-m-d'),
				'type' => '2',
				'customer_id	' => $this->input->post('customer_code'),
				'order_no' => $this->uri->segment(3),
				'amount' => $paid_now,
				'narration' => $narration,
); 	
			
			
			$res=$this->insert->insert_dat1($data5,'cash');
			}
	
 
 $delivered_any = FALSE;
 $order_sr_list = $this->input->post('order_sr');
 $returndel_list = $this->input->post('returndel');
 if (!is_array($order_sr_list))
 {
	 $order_sr_list = array();
 }
 if (!is_array($returndel_list))
 {
	 $returndel_list = array();
 }

 for ($i = 0; $i < count($order_sr_list); $i++)
{
	$returndel_val = isset($returndel_list[$i]) ? strtolower(trim((string) $returndel_list[$i])) : '';
	if ($returndel_val === 'yes')
	{
	$delivered_any = TRUE;
	$data = array();
	$data ['DTRNNO'] = $last_dmst;
	$data ['ORDER_TRNNO'] = $this->uri->segment(3);
	$data ['ORDERSR'] = $order_sr_list[$i];
	$data ['ord_dtl_date'] = date('Y-m-d');
   
  
 
  $res=$this->insert->insert_dat1($data,'ddtl');

   $data1 = array(
				'status' => 'DELIVER',
);				 

							$last = $this->uri->segment(3);
							$last2 = $order_sr_list[$i];
				 	$res=$this->insert->entry_update3_transfer($last,$last2,$data1,'transfer_mst');
  	 

	}
  
}

			$this->db->trans_complete();
			if ( ! $this->db->trans_status())
			{
				$this->session->set_flashdata('suss', 'incomplete');
				redirect('Order/order_issue');
				return;
			}

			if (isset($this->dashboard_data) && is_object($this->dashboard_data) && method_exists($this->dashboard_data, 'clear_dashboard_summary_cache'))
			{
				$this->dashboard_data->clear_dashboard_summary_cache();
			}

if ($delivered_any)
{
	$order_id = (int) $this->uri->segment(3);
	$customer_id = (int) $this->input->post('customer_code');
	$this->load->library('notification_service');
	$notify_del = $this->notification_service->trigger('delivery_confirm', $order_id, array(
		'customer_id' => $customer_id,
		'balance' => (float) $bal,
		'trigger_source' => 'order_process_del',
		'allow_resend' => TRUE,
		'defer_dispatch' => TRUE,
	));
	$this->notification_service->stash_delivery_flash($notify_del);
	$this->notification_service->stash_whatsapp_flash($notify_del);

	if ($pending_flag === 'YES' && $bal > 0)
	{
		$notify_pay = $this->notification_service->trigger('payment_reminder', $order_id, array(
			'balance' => (float) $bal,
			'due_date' => $paid_date,
			'customer_id' => $customer_id,
			'trigger_source' => 'delivery_pending_balance',
			'allow_resend' => TRUE,
			'defer_dispatch' => TRUE,
		));
		if (empty($notify_del['dispatched']))
		{
			$this->notification_service->stash_delivery_flash($notify_pay);
		}
	}

	$this->load->helper('flash');
	app_set_success_flash(t('order_delivered_success'));
}

		$wants_json = (
			strtolower((string) $this->input->get_request_header('X-Requested-With', TRUE)) === 'xmlhttprequest'
			|| strtolower((string) $this->input->post('ajax', TRUE)) === '1'
			|| strpos((string) $this->input->get_request_header('Accept', TRUE), 'application/json') !== FALSE
		);
		if ($wants_json)
		{
			while (ob_get_level() > 0)
			{
				@ob_end_clean();
			}
			header('Content-Type: application/json; charset=UTF-8');
			header('Cache-Control: no-store, no-cache, must-revalidate');
			$order_id_out = (int) $this->uri->segment(3);
			$ok = ! empty($delivered_any);
			echo json_encode(array(
				'success' => $ok,
				'order_id' => $order_id_out,
				'delivered' => $ok,
				'message' => $ok
					? (function_exists('t') ? t('order_delivered_success') : 'Delivered')
					: (function_exists('t') ? t('order_status_no_ready') : 'Nothing delivered'),
			), JSON_UNESCAPED_UNICODE);
			return;
		}

		$redirect_to = trim((string) $this->input->post('redirect_to', TRUE));
		if ($redirect_to !== '' && strpos($redirect_to, '://') === FALSE && strpos($redirect_to, '//') !== 0)
		{
			redirect($redirect_to);
			return;
		}
		redirect('Order/order_issue'); 
}
}
