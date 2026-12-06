<?php
/**
 * Built-in pattern SMS gateway (10.34.88).
 *
 * Lets MoboCore send its order SMS and the wallet alert without the Persian
 * WooCommerce SMS plugin. Pattern (template) sends only. Supported providers:
 * Kavenegar, sms.ir, IPPanel Edge, Melipayamak and FarazSMS.
 *
 * Owner decision: when a provider is selected here it always wins over Persian
 * WooCommerce SMS; there is no silent fallback between the two.
 *
 * Template format (the same text the Persian WooCommerce SMS pattern format
 * uses in the MoboCore guide):
 *
 *   pattern:<pattern code>
 *   <variable name>:<value with {placeholders}>
 *
 * Every provider accepts one recipient per call, so a send is one request per
 * recipient. All validation runs for every recipient before the first remote
 * call; an error from prepare() therefore means nothing was sent.
 *
 * The API key is a secret: it is never logged, never put in an error message
 * and redacted from any provider text that echoes it.
 *
 * PHP 7.4 compatible.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Mobo_Core_SMS_Gateway {

	const OPTION_PROVIDER = 'mobo_core_sms_gateway_provider';
	const OPTION_SECRET   = 'mobo_core_sms_gateway_secret';
	const OPTION_USERNAME = 'mobo_core_sms_gateway_username';
	const OPTION_SENDER   = 'mobo_core_sms_gateway_sender';

	const TIMEOUT = 15;

	/* Pre-dispatch error codes: returned before any remote call. */
	const ERR_NOT_READY     = 'mobo_core_sms_gateway_not_ready';
	const ERR_PATTERN       = 'mobo_core_sms_pattern_invalid';
	const ERR_PLACEHOLDER   = 'mobo_core_sms_placeholder_unknown';
	const ERR_VALUE         = 'mobo_core_sms_pattern_value_invalid';
	const ERR_RECIPIENT     = 'mobo_core_sms_recipient_invalid';

	const KAVENEGAR_URL   = 'https://api.kavenegar.com/v1/%s/verify/lookup.json';
	const SMSIR_URL       = 'https://api.sms.ir/v1/send/verify';
	const IPPANEL_URL     = 'https://edge.ippanel.com/v1/api/send';
	const MELIPAYAMAK_URL = 'https://rest.payamak-panel.com/api/SendSMS/BaseServiceNumber';
	const FARAZ_URL       = 'https://api.iranpayamak.com/ws/v1/sms/pattern';

	/**
	 * Provider keys and admin labels.
	 *
	 * @return array
	 */
	public static function providers() {
		return array(
			'kavenegar'    => 'کاوه‌نگار',
			'smsir'        => 'sms.ir',
			'ippanel_edge' => 'IPPanel Edge',
			'melipayamak'  => 'ملی پیامک',
			'farazsms'     => 'فراز اس‌ام‌اس',
		);
	}

	/** @return string Selected provider key, '' when the built-in gateway is off. */
	public static function provider() {
		$provider  = sanitize_key( (string) Mobo_Core_Settings::get( self::OPTION_PROVIDER, '' ) );
		$providers = self::providers();
		return isset( $providers[ $provider ] ) ? $provider : '';
	}

	/** @return string Admin label of the selected provider. */
	public static function provider_label( $provider = null ) {
		$provider  = null === $provider ? self::provider() : (string) $provider;
		$providers = self::providers();
		return isset( $providers[ $provider ] ) ? $providers[ $provider ] : '';
	}

	/** @return bool True when a provider is selected (it then wins over Persian WooCommerce SMS). */
	public static function selected() {
		return '' !== self::provider();
	}

	/** @return bool Provider needs a sending line number. */
	public static function needs_sender( $provider ) {
		return in_array( (string) $provider, array( 'ippanel_edge', 'farazsms' ), true );
	}

	/** @return bool Provider needs a panel username. */
	public static function needs_username( $provider ) {
		return 'melipayamak' === (string) $provider;
	}

	/** @return bool An API key is stored (the value itself is never returned to the UI). */
	public static function has_secret() {
		return '' !== self::secret();
	}

	/** @return string Stored API key. */
	private static function secret() {
		return trim( (string) Mobo_Core_Settings::get( self::OPTION_SECRET, '' ) );
	}

	/**
	 * Missing settings of the selected provider, as admin labels.
	 *
	 * @return array
	 */
	public static function missing_settings() {
		$provider = self::provider();
		if ( '' === $provider ) {
			return array( 'سرویس پیامک' );
		}
		$missing = array();
		if ( ! self::has_secret() ) {
			$missing[] = 'کلید API';
		}
		if ( self::needs_username( $provider ) && '' === trim( (string) Mobo_Core_Settings::get( self::OPTION_USERNAME, '' ) ) ) {
			$missing[] = 'نام کاربری پنل';
		}
		if ( self::needs_sender( $provider ) && '' === self::sender_digits() ) {
			$missing[] = 'شماره خط ارسال';
		}
		return $missing;
	}

	/** @return bool Provider selected and every required setting present. */
	public static function is_ready() {
		return self::selected() && empty( self::missing_settings() );
	}

	/** @return string Sending line, digits only (Persian digits converted). */
	private static function sender_digits() {
		$raw = self::to_latin_digits( (string) Mobo_Core_Settings::get( self::OPTION_SENDER, '' ) );
		$plus = 0 === strpos( ltrim( $raw ), '+' );
		$digits = preg_replace( '/[^0-9]/', '', $raw );
		$digits = is_string( $digits ) ? $digits : '';
		return ( $plus && '' !== $digits ) ? '+' . $digits : $digits;
	}

	/**
	 * Parse "pattern:CODE" plus "name:value" lines.
	 *
	 * @param string $template Raw template (placeholders not rendered yet).
	 * @return array|WP_Error array( 'code' => string, 'vars' => array name => raw value ).
	 */
	public static function parse_pattern_template( $template ) {
		$code = '';
		$vars = array();
		foreach ( preg_split( '/\r\n|\r|\n/', (string) $template ) as $line ) {
			$line = trim( (string) $line );
			if ( '' === $line ) {
				continue;
			}
			$pos = strpos( $line, ':' );
			if ( false === $pos ) {
				return new WP_Error( self::ERR_PATTERN, 'متن ذخیره‌شده شکل الگو ندارد (خط «' . self::short( $line ) . '»). سرویس پیامک فقط پیامک الگو می‌فرستد؛ کد الگو و متغیرها را در تب پیامک وارد کنید.' );
			}
			$name  = trim( substr( $line, 0, $pos ) );
			$value = trim( substr( $line, $pos + 1 ) );
			if ( 'pattern' === strtolower( $name ) ) {
				if ( '' !== $code ) {
					return new WP_Error( self::ERR_PATTERN, 'الگو بیش از یک کد الگو دارد.' );
				}
				$code = $value;
				if ( '' === $code ) {
					return new WP_Error( self::ERR_PATTERN, 'کد الگو خالی است.' );
				}
				continue;
			}
			if ( ! preg_match( '/^[^\s:{}]{1,64}$/u', $name ) ) {
				return new WP_Error( self::ERR_PATTERN, 'نام متغیر «' . self::short( $name ) . '» معتبر نیست؛ نام متغیر فاصله یا آکولاد ندارد.' );
			}
			if ( array_key_exists( $name, $vars ) ) {
				return new WP_Error( self::ERR_PATTERN, 'متغیر «' . self::short( $name ) . '» دو بار در الگو آمده است.' );
			}
			$vars[ $name ] = $value;
		}
		if ( '' === $code ) {
			return new WP_Error( self::ERR_PATTERN, 'کد الگو وارد نشده است. در تب پیامک، کد الگوی پنل پیامک را وارد کنید.' );
		}
		return array( 'code' => $code, 'vars' => $vars );
	}

	/**
	 * Replace placeholders in every variable value, in one pass over the
	 * template text. An unknown placeholder in the TEMPLATE is an error, so a
	 * customer never receives a raw "{tag}"; substituted data (a customer or
	 * product name containing braces) is never scanned or expanded again.
	 *
	 * @param array $vars Name => raw value.
	 * @param array $tags '{tag}' => value.
	 * @return array|WP_Error Name => final value.
	 */
	public static function render_vars( $vars, $tags ) {
		$map = array();
		foreach ( (array) $tags as $tag => $value ) {
			$map[ strtolower( (string) $tag ) ] = is_scalar( $value ) ? (string) $value : '';
		}
		$out = array();
		foreach ( (array) $vars as $name => $raw ) {
			if ( preg_match_all( '/\{[A-Za-z0-9_\-]+\}/', (string) $raw, $found ) ) {
				foreach ( $found[0] as $tag ) {
					if ( ! array_key_exists( strtolower( $tag ), $map ) ) {
						return new WP_Error( self::ERR_PLACEHOLDER, 'متغیر «' . self::short( (string) $name ) . '» شورت‌کد ناشناخته ' . $tag . ' دارد. فهرست شورت‌کدها در «راهنمای الگو و شورت‌کدها» در تب پیامک است.' );
					}
				}
			}
			$value = preg_replace_callback(
				'/\{[A-Za-z0-9_\-]+\}/',
				function ( $m ) use ( $map ) {
					return $map[ strtolower( $m[0] ) ];
				},
				(string) $raw
			);
			$out[ (string) $name ] = self::clean_value( is_string( $value ) ? $value : '' );
		}
		return $out;
	}

	/**
	 * One line, no edge whitespace / zero-width marks; an empty value becomes "-"
	 * (FarazSMS rejects the whole SMS for an empty variable; the others require a
	 * value as well).
	 *
	 * @param string $value Value.
	 * @return string
	 */
	public static function clean_value( $value ) {
		$value = (string) $value;
		if ( function_exists( 'mb_check_encoding' ) && ! mb_check_encoding( $value, 'UTF-8' ) ) {
			$value = function_exists( 'mb_convert_encoding' ) ? (string) mb_convert_encoding( $value, 'UTF-8', 'UTF-8' ) : '';
		}
		$value = (string) preg_replace( '/[\r\n\t]+/u', ' ', $value );
		$edge  = '[\s\x{00A0}\x{200B}\x{200C}\x{200D}\x{200E}\x{200F}\x{2060}\x{FEFF}]+';
		$clean = preg_replace( '/^' . $edge . '|' . $edge . '$/u', '', $value );
		$value = is_string( $clean ) ? $clean : trim( $value );
		return '' === $value ? '-' : $value;
	}

	/**
	 * Validate and build one request per recipient. Nothing is sent here.
	 *
	 * @param array  $recipients Normalized Iranian mobiles (09XXXXXXXXX).
	 * @param string $code Pattern code.
	 * @param array  $values Rendered variable values.
	 * @return array|WP_Error List of array( 'mobile', 'url', 'args' ).
	 */
	public static function prepare( $recipients, $code, $values ) {
		if ( ! self::is_ready() ) {
			$missing = self::missing_settings();
			return new WP_Error( self::ERR_NOT_READY, 'سرویس پیامک داخلی کامل تنظیم نشده است' . ( empty( $missing ) ? '.' : ': ' . implode( '، ', $missing ) . '.' ) );
		}
		$provider = self::provider();
		$code     = trim( (string) $code );
		$values   = (array) $values;

		$check = self::validate_for_provider( $provider, $code, $values );
		if ( is_wp_error( $check ) ) {
			return $check;
		}

		$out = array();
		foreach ( array_values( (array) $recipients ) as $mobile ) {
			$mobile = (string) $mobile;
			if ( ! preg_match( '/^09[0-9]{9}$/', $mobile ) ) {
				return new WP_Error( self::ERR_RECIPIENT, 'شماره گیرنده «' . self::short( $mobile ) . '» شماره موبایل معتبر ایران نیست.' );
			}
			$request = self::build_request( $provider, $mobile, $code, $values );
			if ( is_wp_error( $request ) ) {
				return $request;
			}
			$request['mobile'] = $mobile;
			$out[]             = $request;
		}
		if ( empty( $out ) ) {
			return new WP_Error( self::ERR_RECIPIENT, 'شماره گیرنده معتبری وجود ندارد.' );
		}
		return $out;
	}

	/**
	 * Provider rules that do not depend on the recipient.
	 *
	 * @return true|WP_Error
	 */
	private static function validate_for_provider( $provider, $code, $values ) {
		if ( '' === $code || strlen( $code ) > 100 || preg_match( '/\s/u', $code ) ) {
			return new WP_Error( self::ERR_PATTERN, 'کد الگو خالی، طولانی یا دارای فاصله است.' );
		}
		switch ( $provider ) {
			case 'kavenegar':
				$limits = array( 'token' => 0, 'token2' => 0, 'token3' => 0, 'token10' => 5, 'token20' => 8 );
				if ( ! isset( $values['token'] ) ) {
					return new WP_Error( self::ERR_PATTERN, 'کاوه‌نگار متغیر token را لازم دارد.' );
				}
				foreach ( $values as $name => $value ) {
					if ( ! array_key_exists( $name, $limits ) ) {
						return new WP_Error( self::ERR_PATTERN, 'کاوه‌نگار فقط متغیرهای token، token2، token3، token10 و token20 را می‌پذیرد؛ «' . self::short( $name ) . '» مجاز نیست.' );
					}
					if ( self::length( $value ) > 100 ) {
						return new WP_Error( self::ERR_VALUE, 'مقدار ' . $name . ' بیشتر از ۱۰۰ کاراکتر است.' );
					}
					$spaces = preg_match_all( '/\s/u', $value );
					if ( $spaces > $limits[ $name ] ) {
						return new WP_Error(
							self::ERR_VALUE,
							0 === $limits[ $name ]
								? 'در کاوه‌نگار مقدار ' . $name . ' نباید فاصله داشته باشد (مقدار فعلی: «' . self::short( $value ) . '»). برای متن چندکلمه‌ای از token10 (تا ۵ فاصله) یا token20 (تا ۸ فاصله) استفاده کنید.'
								: 'در کاوه‌نگار مقدار ' . $name . ' حداکثر ' . $limits[ $name ] . ' فاصله می‌پذیرد.'
						);
					}
				}
				return true;

			case 'smsir':
				if ( ! preg_match( '/^[0-9]{1,18}$/', $code ) ) {
					return new WP_Error( self::ERR_PATTERN, 'در sms.ir کد الگو (templateId) باید عدد باشد.' );
				}
				foreach ( $values as $name => $value ) {
					if ( self::length( $value ) > 25 ) {
						return new WP_Error( self::ERR_VALUE, 'در sms.ir هر مقدار حداکثر ۲۵ کاراکتر است؛ مقدار «' . self::short( $name ) . '» طولانی‌تر است.' );
					}
				}
				return true;

			case 'melipayamak':
				if ( ! preg_match( '/^[0-9]{1,18}$/', $code ) ) {
					return new WP_Error( self::ERR_PATTERN, 'در ملی پیامک کد الگو (bodyId) باید عدد باشد.' );
				}
				foreach ( $values as $name => $value ) {
					if ( false !== strpos( $value, ';' ) ) {
						return new WP_Error( self::ERR_VALUE, 'در ملی پیامک مقدار متغیر نباید «;» داشته باشد (متغیر «' . self::short( $name ) . '»).' );
					}
				}
				return true;

			case 'farazsms':
				foreach ( $values as $name => $value ) {
					if ( ! preg_match( '/^[a-zA-Z_][a-zA-Z0-9_]*$/', (string) $name ) ) {
						return new WP_Error( self::ERR_PATTERN, 'در فراز اس‌ام‌اس نام متغیر فقط حروف انگلیسی، عدد و _ است؛ «' . self::short( $name ) . '» مجاز نیست.' );
					}
				}
				if ( ! preg_match( '/^[0-9]+$/', self::sender_digits() ) ) {
					return new WP_Error( self::ERR_NOT_READY, 'شماره خط ارسال فراز اس‌ام‌اس باید فقط رقم باشد، دقیقاً همان‌طور که در پنل فراز نوشته شده (بدون +).' );
				}
				return true;

			case 'ippanel_edge':
				foreach ( $values as $name => $value ) {
					if ( ! preg_match( '/^[A-Za-z0-9_\-]{1,64}$/', (string) $name ) ) {
						return new WP_Error( self::ERR_PATTERN, 'در IPPanel نام متغیر فقط حروف انگلیسی، عدد، _ و - است؛ «' . self::short( $name ) . '» مجاز نیست.' );
					}
				}
				return true;
		}
		return new WP_Error( self::ERR_NOT_READY, 'سرویس پیامک انتخاب‌شده پشتیبانی نمی‌شود.' );
	}

	/**
	 * Build the HTTP request of one recipient.
	 *
	 * @return array|WP_Error array( 'url', 'args' ).
	 */
	private static function build_request( $provider, $mobile, $code, $values ) {
		$key  = self::secret();
		$base = array(
			'method'      => 'POST',
			'timeout'     => self::TIMEOUT,
			'redirection' => 0,
		);

		switch ( $provider ) {
			case 'kavenegar':
				$body = array( 'receptor' => $mobile, 'template' => $code );
				foreach ( $values as $name => $value ) {
					$body[ $name ] = $value;
				}
				return array(
					'url'  => sprintf( self::KAVENEGAR_URL, rawurlencode( $key ) ),
					'args' => $base + array( 'body' => $body ),
				);

			case 'smsir':
				$parameters = array();
				foreach ( $values as $name => $value ) {
					$parameters[] = array( 'name' => (string) $name, 'value' => (string) $value );
				}
				$json = self::json( array( 'mobile' => substr( $mobile, 1 ), 'templateId' => (int) $code, 'parameters' => $parameters ) );
				if ( is_wp_error( $json ) ) {
					return $json;
				}
				return array(
					'url'  => self::SMSIR_URL,
					'args' => $base + array(
						'headers' => array( 'Content-Type' => 'application/json', 'Accept' => 'text/plain', 'x-api-key' => $key ),
						'body'    => $json,
					),
				);

			case 'ippanel_edge':
				$json = self::json(
					array(
						'sending_type' => 'pattern',
						'from_number'  => self::e164( self::sender_digits() ),
						'code'         => $code,
						'recipients'   => array( '+98' . substr( $mobile, 1 ) ),
						'params'       => empty( $values ) ? new stdClass() : (object) $values,
					)
				);
				if ( is_wp_error( $json ) ) {
					return $json;
				}
				return array(
					'url'  => self::IPPANEL_URL,
					'args' => $base + array(
						'headers' => array( 'Content-Type' => 'application/json', 'Accept' => 'application/json', 'Authorization' => $key ),
						'body'    => $json,
					),
				);

			case 'melipayamak':
				return array(
					'url'  => self::MELIPAYAMAK_URL,
					'args' => $base + array(
						'body' => array(
							'username' => trim( (string) Mobo_Core_Settings::get( self::OPTION_USERNAME, '' ) ),
							'password' => $key,
							'text'     => implode( ';', array_values( $values ) ),
							'to'       => $mobile,
							'bodyId'   => (int) $code,
						),
					),
				);

			case 'farazsms':
				$json = self::json(
					array(
						'code'          => $code,
						'recipient'     => $mobile,
						'attributes'    => empty( $values ) ? new stdClass() : (object) $values,
						'line_number'   => self::sender_digits(),
						'number_format' => 'english',
					)
				);
				if ( is_wp_error( $json ) ) {
					return $json;
				}
				return array(
					'url'  => self::FARAZ_URL,
					'args' => $base + array(
						'headers' => array( 'Content-Type' => 'application/json', 'Accept' => 'application/json', 'Api-Key' => $key ),
						'body'    => $json,
					),
				);
		}
		return new WP_Error( self::ERR_NOT_READY, 'سرویس پیامک انتخاب‌شده پشتیبانی نمی‌شود.' );
	}

	/**
	 * Send prepared requests, one per recipient. Every recipient is attempted
	 * (each is a different person, so no request is ever repeated).
	 *
	 * @param array $prepared Output of prepare().
	 * @return array array( 'ok' => bool, 'accepted' => list, 'failed' => mobile => reason, 'warnings' => list ).
	 */
	public static function dispatch( $prepared ) {
		$result   = array( 'ok' => false, 'accepted' => array(), 'failed' => array(), 'warnings' => array() );
		$provider = self::provider();
		foreach ( (array) $prepared as $request ) {
			$mobile = isset( $request['mobile'] ) ? (string) $request['mobile'] : '';
			try {
				$response = wp_remote_post( (string) $request['url'], (array) $request['args'] );
			} catch ( Throwable $e ) {
				$response = new WP_Error( 'mobo_core_sms_http_exception', 'exception' );
			}
			$outcome = self::interpret( $provider, $response );
			if ( $outcome['ok'] ) {
				$result['accepted'][] = $mobile;
				foreach ( $outcome['warnings'] as $warning ) {
					$result['warnings'][] = $warning;
				}
			} else {
				$result['failed'][ $mobile ] = $outcome['reason'];
			}
		}
		$result['warnings'] = array_values( array_unique( $result['warnings'] ) );
		$result['ok']       = ! empty( $result['accepted'] ) && empty( $result['failed'] );
		return $result;
	}

	/**
	 * Decide success from one provider response.
	 *
	 * @param string         $provider Provider.
	 * @param array|WP_Error $response wp_remote_post() result.
	 * @return array array( 'ok' => bool, 'reason' => string, 'warnings' => list ).
	 */
	public static function interpret( $provider, $response ) {
		$out = array( 'ok' => false, 'reason' => '', 'warnings' => array() );
		if ( is_wp_error( $response ) ) {
			$out['reason'] = 'ارتباط با سرویس پیامک برقرار نشد؛ نتیجه نامشخص است (' . self::safe_text( $response->get_error_message() ) . ').';
			return $out;
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		$raw  = (string) wp_remote_retrieve_body( $response );
		$data = json_decode( $raw, true );
		$data = is_array( $data ) ? $data : array();

		$ok     = false;
		$detail = '';
		switch ( $provider ) {
			case 'kavenegar':
				$status = isset( $data['return']['status'] ) ? (int) $data['return']['status'] : 0;
				$ok     = 200 === $code && 200 === $status;
				$detail = isset( $data['return']['message'] ) ? $data['return']['message'] : '';
				break;
			case 'smsir':
				$ok     = $code >= 200 && $code < 300 && isset( $data['status'] ) && 1 === (int) $data['status'];
				$detail = isset( $data['message'] ) ? $data['message'] : '';
				break;
			case 'ippanel_edge':
				$ok     = $code >= 200 && $code < 300 && isset( $data['meta']['status'] ) && true === $data['meta']['status'];
				$detail = isset( $data['meta']['message'] ) ? $data['meta']['message'] : '';
				break;
			case 'melipayamak':
				$value  = isset( $data['Value'] ) && is_scalar( $data['Value'] ) ? (string) $data['Value'] : '';
				$ok     = $code >= 200 && $code < 300 && (bool) preg_match( '/^[0-9]{16,}$/', $value );
				$detail = isset( $data['StrRetStatus'] ) ? $data['StrRetStatus'] . ( '' !== $value ? ' (' . $value . ')' : '' ) : $value;
				break;
			case 'farazsms':
				$ok     = $code >= 200 && $code < 300 && isset( $data['status'] ) && 'success' === $data['status'];
				$detail = isset( $data['message'] ) ? $data['message'] : ( isset( $data['messages'] ) ? $data['messages'] : '' );
				if ( isset( $data['data'] ) && is_array( $data['data'] ) && ! $ok ) {
					$detail = $data['data'];
				}
				if ( $ok && ! empty( $data['warnings'] ) && is_array( $data['warnings'] ) ) {
					foreach ( $data['warnings'] as $warning ) {
						if ( is_array( $warning ) ) {
							$text = self::flatten( isset( $warning['message'] ) ? $warning['message'] : ( isset( $warning['code'] ) ? $warning['code'] : '' ) );
							if ( ! empty( $warning['remedy'] ) ) {
								$text .= ' — ' . self::flatten( $warning['remedy'] );
							}
							$text = self::safe_text( $text );
							if ( '' !== $text ) {
								$out['warnings'][] = $text;
							}
						}
					}
				}
				break;
		}

		if ( $ok ) {
			$out['ok'] = true;
			return $out;
		}
		$detail = self::safe_text( self::flatten( $detail ) );
		if ( $code >= 500 || 0 === $code ) {
			$out['reason'] = 'سرویس پیامک خطای داخلی داد (HTTP ' . $code . ')؛ نتیجه نامشخص است' . ( '' !== $detail ? ': ' . $detail : '.' );
		} else {
			$out['reason'] = 'سرویس پیامک درخواست را نپذیرفت (HTTP ' . $code . ')' . ( '' !== $detail ? ': ' . $detail : '.' );
		}
		return $out;
	}

	/** @return string IPPanel from_number in E.164. */
	public static function e164( $sender ) {
		$sender = (string) $sender;
		if ( 0 === strpos( $sender, '+' ) ) {
			return $sender;
		}
		if ( 0 === strpos( $sender, '0098' ) ) {
			return '+' . substr( $sender, 2 );
		}
		if ( 0 === strpos( $sender, '98' ) ) {
			return '+' . $sender;
		}
		if ( 0 === strpos( $sender, '0' ) ) {
			return '+98' . substr( $sender, 1 );
		}
		return '+98' . $sender;
	}

	/** @return string|WP_Error */
	private static function json( $data ) {
		$json = json_encode( $data, JSON_UNESCAPED_UNICODE );
		if ( ! is_string( $json ) ) {
			return new WP_Error( self::ERR_VALUE, 'مقدار متغیرها قابل تبدیل به JSON نبود.' );
		}
		return $json;
	}

	/** @return string Bounded admin-safe text with the API key redacted. */
	public static function safe_text( $text ) {
		$text = (string) $text;
		$key  = self::secret();
		if ( '' !== $key ) {
			$text = str_replace( array( $key, rawurlencode( $key ) ), '[redacted]', $text );
		}
		$text = function_exists( 'sanitize_text_field' ) ? sanitize_text_field( $text ) : trim( strip_tags( $text ) );
		return function_exists( 'mb_substr' ) ? mb_substr( $text, 0, 200 ) : substr( $text, 0, 200 );
	}

	/** @return string */
	private static function flatten( $value ) {
		if ( is_scalar( $value ) ) {
			return (string) $value;
		}
		if ( is_array( $value ) ) {
			$parts = array();
			array_walk_recursive(
				$value,
				function ( $item ) use ( &$parts ) {
					if ( is_scalar( $item ) ) {
						$parts[] = (string) $item;
					}
				}
			);
			return implode( ' ', $parts );
		}
		return '';
	}

	/** @return int */
	private static function length( $value ) {
		return function_exists( 'mb_strlen' ) ? mb_strlen( (string) $value, 'UTF-8' ) : strlen( (string) $value );
	}

	/** @return string */
	private static function short( $text ) {
		$text = (string) $text;
		return function_exists( 'mb_substr' ) ? mb_substr( $text, 0, 40 ) : substr( $text, 0, 40 );
	}

	/** @return string */
	private static function to_latin_digits( $text ) {
		return strtr(
			(string) $text,
			array(
				'۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4',
				'۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
				'٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4',
				'٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
			)
		);
	}
}
