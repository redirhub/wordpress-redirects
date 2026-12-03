<?php
/**
 * Sends report lines to the `@hits` address.
 *
 * @package RedirHub\Redirects
 */

namespace RedirHub\Redirects;

defined( 'ABSPATH' ) || exit;

/**
 * Integration-spec, "Reports": one Apache combined line per redirect, frame page and reported
 * 404, posted with the integration key, at most 100 lines and 64 KB a request, 2 second timeout,
 * dropped on failure and never retried. The visitor never waits: lines go out after the answer
 * (Background). Where PHP cannot release the visitor first (a page of the site on mod_php), the
 * lines wait in a queue that WP-Cron sends in its own background request: one option per request
 * (QUEUE_<id>), each taken by deleting it, so a request that adds lines while WP-Cron sends the
 * queue neither loses them nor has them sent twice.
 */
final class Reporter {

	/** The WP-Cron hook that sends the queue. */
	const HOOK = 'redirhub_redirects_report';

	/** The options of the queue start with this: QUEUE_<id>, one per request. */
	const QUEUE = 'redirhub_redirects_queue';

	/** Requests the queue holds at most; the lines of more are dropped. */
	const MAX_QUEUE = 1000;

	const MAX_LINES = 100;
	const MAX_BYTES = 65536;
	const TIMEOUT   = 2;

	/**
	 * This request's lines.
	 *
	 * @var list<string>
	 */
	private static $lines = array();

	/**
	 * Where they go.
	 *
	 * @var string
	 */
	private static $url = '';

	/**
	 * Adds a line; it is sent at the end of the request.
	 *
	 * @param string $line     The report line.
	 * @param string $hits_url The `@hits` address of the rules in use.
	 */
	public static function add( string $line, string $hits_url ): void {
		if ( ! Settings::reports() ) {
			return;
		}
		if ( array() === self::$lines ) {
			Background::defer( array( self::class, 'flush' ) );
		}
		self::$lines[] = $line;
		self::$url     = $hits_url;
	}

	/**
	 * Shutdown: sends this request's lines, or queues them for WP-Cron when the visitor would wait.
	 *
	 * @param bool $finished Whether the visitor already has the whole answer.
	 */
	public static function flush( bool $finished ): void {
		$lines       = self::$lines;
		self::$lines = array();
		if ( array() === $lines ) {
			return;
		}
		if ( $finished ) {
			self::send( $lines, self::$url );

			return;
		}
		self::queue( $lines, self::$url );
	}

	/**
	 * WP-Cron: sends the queued lines. Each entry is taken by deleting it, and only the run that
	 * deleted it sends it.
	 */
	public static function send_queue(): void {
		global $wpdb;
		$by_url = array();
		foreach ( self::queued() as $name ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the value as stored, read with the delete that claims it.
			$raw = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $name ) );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- a claim: only the run whose delete removes the row sends it.
			$claimed = $wpdb->delete( $wpdb->options, array( 'option_name' => $name ) );
			wp_cache_delete( $name, 'options' );
			$entry = maybe_unserialize( (string) $raw );
			if ( 1 !== $claimed || ! is_array( $entry ) || empty( $entry['lines'] ) || empty( $entry['url'] ) ) {
				continue;
			}
			$url            = (string) $entry['url'];
			$by_url[ $url ] = array_merge( $by_url[ $url ] ?? array(), array_values( $entry['lines'] ) );
		}
		foreach ( $by_url as $url => $lines ) {
			self::send( $lines, (string) $url );
		}
	}

	/** Removes the queue (disconnecting). */
	public static function clear_queue(): void {
		foreach ( self::queued() as $name ) {
			delete_option( $name );
		}
	}

	/**
	 * The queue's options, oldest first.
	 *
	 * @return list<string>
	 */
	private static function queued(): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the queue is a set of options found by their prefix.
		$names = $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s ORDER BY option_id", $wpdb->esc_like( self::QUEUE ) . '%' ) );

		return array_map( 'strval', (array) $names );
	}

	/**
	 * Posts lines in batches of at most MAX_LINES lines and MAX_BYTES bytes.
	 *
	 * @param list<string> $lines The lines.
	 * @param string       $url   The `@hits` address.
	 */
	public static function send( array $lines, string $url ): void {
		$key = Settings::key();
		if ( '' === $key || '' === $url ) {
			return;
		}
		// The key goes only to an HTTPS address (any address on a local or development site).
		if ( 0 !== stripos( $url, 'https://' ) && Sync::reject_unsafe_urls() ) {
			Log::warn( 'report-http', 'reports not sent: the @hits address is not HTTPS' );

			return;
		}
		$batch = array();
		$bytes = 0;
		foreach ( $lines as $line ) {
			$size = strlen( $line ) + 1;
			if ( array() !== $batch && ( count( $batch ) >= self::MAX_LINES || $bytes + $size > self::MAX_BYTES ) ) {
				self::post( $batch, $url, $key );
				$batch = array();
				$bytes = 0;
			}
			$batch[] = $line;
			$bytes  += $size;
		}
		if ( array() !== $batch ) {
			self::post( $batch, $url, $key );
		}
	}

	/**
	 * One request to the `@hits` address. A failure drops the lines and is noted.
	 *
	 * @param list<string> $lines The lines.
	 * @param string       $url   The address.
	 * @param string       $key   The integration key.
	 */
	private static function post( array $lines, string $url, string $key ): void {
		$body    = implode( "\n", $lines ) . "\n";
		$headers = array(
			'Authorization' => 'Bearer ' . $key,
			'Content-Type'  => 'text/plain',
		);
		if ( function_exists( 'gzencode' ) ) {
			$zipped = gzencode( $body );
			if ( false !== $zipped ) {
				$body                        = $zipped;
				$headers['Content-Encoding'] = 'gzip';
			}
		}
		$response = wp_remote_post(
			$url,
			array(
				'timeout'            => self::TIMEOUT,
				'redirection'        => 0,
				'headers'            => $headers,
				'user-agent'         => Plugin::user_agent(),
				'body'               => $body,
				'reject_unsafe_urls' => Sync::reject_unsafe_urls(),
			)
		);
		if ( is_wp_error( $response ) ) {
			State::note_report( count( $lines ), 'network:' . $response->get_error_message() );
			Log::warn( 'report', 'report dropped: ' . $response->get_error_message() );

			return;
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( $code < 200 || $code > 299 ) {
			State::note_report( count( $lines ), 'http:' . $code );
			Log::warn( 'report', 'report rejected with status ' . $code );

			return;
		}
		State::note_report( count( $lines ) );
	}

	/**
	 * Puts this request's lines in the queue, in an option of their own, and makes sure WP-Cron
	 * sends them.
	 *
	 * @param list<string> $lines The lines.
	 * @param string       $url   The `@hits` address.
	 */
	private static function queue( array $lines, string $url ): void {
		if ( count( self::queued() ) >= self::MAX_QUEUE ) {
			State::note_report( count( $lines ), 'queue:full' );

			return;
		}
		add_option(
			self::QUEUE . '_' . bin2hex( random_bytes( 8 ) ),
			array(
				'lines' => $lines,
				'url'   => $url,
			),
			'',
			false
		);
		if ( ! wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_single_event( time(), self::HOOK );
		}
	}
}
