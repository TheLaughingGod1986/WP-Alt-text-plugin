<?php
/**
 * 4.6.149: pricing/upgrade links carry plugin, utm_source, utm_medium and utm_campaign;
 * nothing else (no site URL, email or licence). Also the currency-aware Growth price label.
 */
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

if ( ! function_exists( 'sanitize_key' ) ) {
	function sanitize_key( $value ) {
		return strtolower( preg_replace( '/[^a-zA-Z0-9_-]/', '', (string) $value ) );
	}
}
if ( ! function_exists( 'wp_parse_url' ) ) {
	function wp_parse_url( $url, $component = -1 ) {
		return parse_url( $url, $component );
	}
}
if ( ! function_exists( 'wp_parse_str' ) ) {
	function wp_parse_str( $string, &$result ) {
		parse_str( $string, $result );
	}
}
if ( ! function_exists( 'add_query_arg' ) ) {
	function add_query_arg( array $args, string $url ) {
		$parts = explode( '#', $url, 2 );
		$base  = $parts[0];
		$sep   = false === strpos( $base, '?' ) ? '?' : '&';
		return $base . $sep . http_build_query( $args ) . ( isset( $parts[1] ) ? '#' . $parts[1] : '' );
	}
}
/*
 * Other tests stub Usage_Tracker in this namespace, so the real class cannot be loaded here.
 * Lift the shipped method out of the source and run it from a scratch class instead.
 */
if ( ! class_exists( 'PricingLinkParamsSubject' ) ) {
	$bbai_src   = (string) file_get_contents( BEEPBEEP_AI_PLUGIN_DIR . 'includes/class-usage-tracker.php' );
	$bbai_start = strpos( $bbai_src, 'public static function with_pricing_params' );
	$bbai_end   = strpos( $bbai_src, 'Get billing portal URL', (int) $bbai_start );
	$bbai_body  = substr( $bbai_src, (int) $bbai_start, (int) $bbai_end - (int) $bbai_start );
	$bbai_body  = substr( $bbai_body, 0, (int) strrpos( $bbai_body, '}' ) + 1 );
	eval( 'final class PricingLinkParamsSubject { ' . $bbai_body . ' }' ); // phpcs:ignore Squiz.PHP.Eval.Discouraged
}

final class PricingLinkParamsTest extends TestCase {

	private function params( string $url ): array {
		$query = (string) parse_url( $url, PHP_URL_QUERY );
		parse_str( $query, $out );
		return $out;
	}

	public function test_pricing_link_gets_the_four_params(): void {
		$url = PricingLinkParamsSubject::with_pricing_params( 'https://oppti.dev/pricing', 'dashboard' );
		$this->assertSame(
			array(
				'plugin'       => 'alt_text',
				'utm_source'   => 'wp-plugin',
				'utm_medium'   => 'alt-text',
				'utm_campaign' => 'dashboard',
			),
			$this->params( $url )
		);
		$this->assertStringStartsWith( 'https://oppti.dev/pricing?', $url );
	}

	public function test_surface_is_sanitised_and_defaults(): void {
		$this->assertSame( 'usage_page', $this->params( PricingLinkParamsSubject::with_pricing_params( 'https://oppti.dev/pricing', 'Usage_Page!' ) )['utm_campaign'] );
		$this->assertSame( 'upgrade', $this->params( PricingLinkParamsSubject::with_pricing_params( 'https://oppti.dev/pricing', '!!!' ) )['utm_campaign'] );
	}

	public function test_no_site_url_email_or_licence_in_the_link(): void {
		$url = PricingLinkParamsSubject::with_pricing_params( 'https://www.oppti.dev/pricing', 'onboarding' );
		$this->assertSame( array( 'plugin', 'utm_source', 'utm_medium', 'utm_campaign' ), array_keys( $this->params( $url ) ) );
		$this->assertStringNotContainsString( '@', $url );
		$this->assertStringNotContainsString( 'site', $url );
		$this->assertStringNotContainsString( 'license', $url );
	}

	public function test_existing_params_are_kept(): void {
		$params = $this->params( PricingLinkParamsSubject::with_pricing_params( 'https://oppti.dev/pricing?plan=growth&utm_source=email', 'dashboard' ) );
		$this->assertSame( 'growth', $params['plan'] );
		$this->assertSame( 'email', $params['utm_source'] );
		$this->assertSame( 'alt_text', $params['plugin'] );
	}

	public function test_other_hosts_and_empty_are_untouched(): void {
		$stripe = 'https://buy.stripe.com/abc123';
		$this->assertSame( $stripe, PricingLinkParamsSubject::with_pricing_params( $stripe, 'dashboard' ) );
		$this->assertSame( 'https://oppti.dev.evil.example/pricing', PricingLinkParamsSubject::with_pricing_params( 'https://oppti.dev.evil.example/pricing', 'dashboard' ) );
		$this->assertSame( '', PricingLinkParamsSubject::with_pricing_params( '', 'dashboard' ) );
	}

	public function test_no_hard_coded_price_in_upsell_templates(): void {
		$files = array(
			'admin/partials/bottom-upsell-cta.php',
			'admin/class-bbai-credit-usage-page.php',
		);
		foreach ( $files as $file ) {
			$source = (string) file_get_contents( BEEPBEEP_AI_PLUGIN_DIR . $file );
			$this->assertStringNotContainsString( '£12.99', str_replace( '/* translators: %s: monthly price with currency symbol, e.g. £12.99 */', '', $source ), $file );
		}
	}
}
