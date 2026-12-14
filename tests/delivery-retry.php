<?php
// Run with: php tests/delivery-retry.php
namespace {
	function wc_get_order( $id ) { return $GLOBALS['order']; }
}

namespace WC_Telegram_Order_Notifications {

	define( 'ABSPATH', __DIR__ );
	define( 'DB_NAME', 'test' );

	function is_admin() { return false; }
	function add_action( ...$args ) {}
	function time() { return $GLOBALS['now'] ?? 1000; }
	function did_action( $hook ) { return $hook === 'action_scheduler_init'; }
	function as_enqueue_async_action( ...$args ) {
		$GLOBALS['queued'][] = $args;
		return 1;
	}
	function as_has_scheduled_action( ...$args ) { return false; }
	function as_schedule_single_action( ...$args ) {
		$GLOBALS['scheduled'][] = $args;
		return 1;
	}

	require dirname( __DIR__ ) . '/woocommerce-telegram-order-notifications.php';

	function expect( $expected, $actual ) {
		if ( $expected !== $actual ) {
			throw new \RuntimeException( 'Expected ' . var_export( $expected, true ) . ', got ' . var_export( $actual, true ) );
		}
	}

	expect( true, schedule_delivery_retry( 42, 0, '-123', false ) );
	expect( true, schedule_delivery_retry( 42, 1, '-123', false ) );
	expect( true, schedule_delivery_retry( 42, 2, '-123', false, 900 ) );
	expect( true, schedule_delivery_retry( 42, 900, '-123', true ) );
	expect( array(
		array( 1060, SEND_HOOK, array( 42, 1, true, '-123', false ), GROUP ),
		array( 1120, SEND_HOOK, array( 42, 2, true, '-123', false ), GROUP ),
		array( 1900, SEND_HOOK, array( 42, 3, true, '-123', false ), GROUP ),
		array( 4600, SEND_HOOK, array( 42, 901, true, '-123', true ), GROUP ),
	), $GLOBALS['scheduled'] );

	echo "Delivery retry checks passed.\n";

	// Exercise the delivery flow with an in-memory order and mocked Telegram responses.
	function get_option( ...$args ) {
		return $GLOBALS['settings'];
	}
	function get_bloginfo( $key ) { return 'Store'; }
	function home_url() { return 'https://store.example'; }
	function wp_parse_url( ...$args ) { return parse_url( ...$args ); }
	function wp_strip_all_tags( $text ) { return strip_tags( $text ); }
	function esc_url_raw( $url, $schemes ) { return $url; }
	function wp_json_encode( $body ) { return json_encode( $body ); }
	function wp_safe_remote_post( $url, $args ) {
		$chat = json_decode( $args['body'], true )['chat_id'];
		$GLOBALS['requests'][] = $chat;
		return array_shift( $GLOBALS['responses'][ $chat ] );
	}
	function is_wp_error( $response ) { return $response === null; }
	function wp_remote_retrieve_response_code( $response ) { return $response[0]; }
	function wp_remote_retrieve_body( $response ) { return json_encode( $response[1] ); }

	class Test_Order {
		public array $meta = array();
		public string $status = 'pending';
		public bool $paid = false;

		public function get_id() { return 42; }
		public function get_meta( $key, ...$args ) { return $this->meta[ $key ] ?? ( $key === CHAT_DELIVERY_META ? array() : '' ); }
		public function update_meta_data( $key, $value ) { $this->meta[ $key ] = $value; }
		public function is_paid() { return $this->paid; }
		public function has_status( $status ) { return $this->status === $status; }
		public function get_currency() { return 'RUB'; }
		public function get_items() { return array(); }
		public function get_total_discount( $exclude_tax ) { return 0; }
		public function get_total() { return 0; }
		public function __call( $name, $args ) { return ''; }
	}
	class_alias( Test_Order::class, 'WC_Order' );

	$attributed_order = new Test_Order();
	expect( false, str_contains( message_for( $attributed_order ), 'Источник трафика' ) );

	$attributed_order->meta = array(
		'_wc_order_attribution_source_type'  => 'utm',
		'_wc_order_attribution_utm_source'   => 'ig',
		'_wc_order_attribution_utm_medium'   => 'social',
		'_wc_order_attribution_utm_content'  => 'link_in_bio',
		'_wc_order_attribution_utm_campaign' => "Promo <sale> &\n partners",
		'_wc_order_attribution_utm_term'     => '(none)',
		'_wc_order_attribution_utm_id'       => '0',
	);
	$message = message_for( $attributed_order );
	expect( true, str_contains( $message, "Источник трафика\nТип: UTM\nИсточник: ig\nКанал: social\nКампания: Promo &lt;sale&gt; &amp; partners\nКонтент: link_in_bio\nID кампании: 0" ) );
	expect( false, str_contains( $message, 'Ключевое слово:' ) );

	$attributed_order->meta = array(
		'_wc_order_attribution_source_type' => 'typein',
		'_wc_order_attribution_utm_source'  => '(direct)',
		'_wc_order_attribution_utm_medium'  => array( 'invalid' ),
	);
	expect( true, str_contains( message_for( $attributed_order ), "Источник трафика\nТип: Прямой заход\n\n" ) );

	$attributed_order->meta = array(
		'_wc_order_attribution_source_type' => 'referral',
		'_wc_order_attribution_referrer'   => 'https://partner.example/path?key=private',
	);
	$message = message_for( $attributed_order );
	expect( true, str_contains( $message, "Источник трафика\nТип: Переход с другого сайта\nИсточник: partner.example\n\n" ) );
	expect( false, str_contains( $message, '?key=' ) );

	echo "Order attribution checks passed.\n";

	$GLOBALS['wpdb'] = new class {
		public string $prefix = 'wp_';
		public function prepare( $sql, $value ) { return $sql; }
		public function get_var( $sql ) { return $GLOBALS['lock_result'] ?? '1'; }
	};
	$GLOBALS['order'] = new Test_Order();
	$GLOBALS['scheduled'] = array();
	$GLOBALS['settings'] = array();
	$GLOBALS['requests'] = array();
	$GLOBALS['responses'] = array(
		'-123' => array(
			null,
			array( 503, array() ),
			array( 429, array( 'ok' => false, 'error_code' => 429, 'parameters' => array( 'retry_after' => 500 ) ) ),
			array( 403, array( 'ok' => false, 'error_code' => 403 ) ),
			array( 200, array( 'ok' => true, 'result' => array( 'message_id' => 123 ) ) ),
		),
		'-456' => array(
			array( 200, array( 'ok' => true, 'result' => array( 'message_id' => 456 ) ) ),
		),
	);

	$GLOBALS['queued'] = array();
	enqueue_automatically( 42 );
	expect( array(), $GLOBALS['queued'] );
	expect( 'ineligible_order', send_order( 42 ) );

	$GLOBALS['order']->status = 'on-hold';
	enqueue_automatically( 42 );
	expect( array( array( SEND_HOOK, array( 42, 0, false ), GROUP ) ), $GLOBALS['queued'] );

	$GLOBALS['lock_result'] = '0';
	expect( 'scheduled', send_order( 42 ) );
	expect( array( 1060, SEND_HOOK, array( 42, 1, true, '', false ), GROUP ), array_shift( $GLOBALS['scheduled'] ) );
	$GLOBALS['lock_result'] = '1';
	expect( 'scheduled', send_order( 42 ) );
	expect( array( 1060, SEND_HOOK, array( 42, 1, true, '', false ), GROUP ), array_shift( $GLOBALS['scheduled'] ) );
	expect( array(), $GLOBALS['requests'] );

	$GLOBALS['settings'] = array( 'WCTON_BOT_TOKEN' => '123:fake-test-token', 'WCTON_CHAT_ID' => '-123,-456' );
	expect( 'scheduled', send_order( 42 ) );
	foreach ( array( 1060, 1180, 1680, 2160 ) as $index => $timestamp ) {
		expect( 1, count( $GLOBALS['scheduled'] ) );
		list( $run_at, $hook, $args ) = array_shift( $GLOBALS['scheduled'] );
		expect( $timestamp, $run_at );
		$GLOBALS['now'] = $run_at;
		expect( SEND_HOOK, $hook );
		expect( array( 42, $index + 1, true, '-123', false ), $args );
		expect( $index === 3 ? 'sent' : 'scheduled', send_order( ...$args ) );
	}
	expect( array(), $GLOBALS['scheduled'] );
	expect( array( '-123', '-456', '-123', '-123', '-123', '-123' ), $GLOBALS['requests'] );
	$GLOBALS['order']->status = 'processing';
	$GLOBALS['order']->paid = true;
	enqueue_automatically( 42 );
	expect( 1, count( $GLOBALS['queued'] ) );
	expect( 'already_sent', send_order( 42 ) );
	expect( array(
		'-123' => array( 'message_id' => 123 ),
		'-456' => array( 'message_id' => 456 ),
	), $GLOBALS['order']->get_meta( CHAT_DELIVERY_META ) );

	echo "Delivery flow checks passed.\n";
}
