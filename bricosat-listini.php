<?php
/**
 * Plugin Name: Bricosat – Listini Danea
 * Description: Listino 1 per i visitatori e Listino 2 per i clienti autenticati, anche nel carrello e nelle confezioni.
 * Version: 1.2.0
 * Requires PHP: 8.0
 * Requires Plugins: woocommerce
 */

namespace Bricosat\Listini;

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/class-product-return.php';
Product_Return::init();

final class Prices {
	private const META = '_bricosat_';
	private const LEGACY = 'meta_product_';
	private const SESSION = 'bricosat_listini_cart';

	public static function init(): void {
		add_action( 'easyfatt_sync_product_prices', array( self::class, 'import' ), 10, 5 );
		foreach ( array( 'woocommerce_product_get_', 'woocommerce_product_variation_get_', 'woocommerce_variation_prices_' ) as $hook ) {
			foreach ( array( 'price', 'regular_price', 'sale_price' ) as $field ) {
				// Packaging applies its supplement afterwards, at priority 100.
				add_filter( $hook . $field, array( self::class, $field ), 20, 2 );
			}
		}
		add_filter( 'woocommerce_product_is_on_sale', array( self::class, 'on_sale' ), 20, 2 );
		add_filter( 'woocommerce_get_variation_prices_hash', array( self::class, 'variation_hash' ) );
		add_filter( 'bricosat_packaging_total_html', array( self::class, 'total_html' ), 10, 5 );
		add_action( 'woocommerce_after_template_part', array( self::class, 'after_price' ) );
		add_action( 'wp_enqueue_scripts', array( self::class, 'registration_styles' ) );
		add_action( 'woocommerce_cart_loaded_from_session', array( self::class, 'refresh_cart' ), 30 );
		add_action( 'woocommerce_after_calculate_totals', array( self::class, 'remember_cart' ), 30 );
		add_action( 'template_redirect', array( self::class, 'private_page' ), 0 );
		add_filter( 'posts_clauses', array( self::class, 'price_query' ), 100 );
		add_filter( 'woocommerce_price_filter_sql', array( self::class, 'widget_range' ), 100 );
	}

	private static function decimal( $value ): string {
		$value = str_replace( ',', '.', trim( (string) $value ) );
		return preg_match( '/^\d+(?:\.\d+)?$/D', $value ) && (float) $value > 0 ? $value : '';
	}

	private static function prefix(): string {
		$mode = get_option( 'easyfatt_sync_settings', array() )['net_or_gross_prices'] ?? 'auto';
		return 'gross' === $mode || ( 'auto' === $mode && ( ! wc_tax_enabled() || wc_prices_include_tax() ) ) ? 'GrossPrice' : 'NetPrice';
	}

	// Older imports stored each price in a separate field. Never mix net and gross.
	private static function amount( $product, string $key ): string {
		$value = $product->get_meta( self::META . $key, true, 'edit' );
		if ( '' === $value ) {
			$value = $product->get_meta( self::LEGACY . $key, true, 'edit' );
		}
		return self::decimal( $value );
	}

	public static function import( $product, $record, $fallback, $prefix, $full ): void {
		foreach ( array( 1, 2 ) as $number ) {
			$key = $prefix . $number;
			if ( $full || isset( $record->{$key} ) || isset( $fallback->{$key} ) ) {
				$value = self::decimal( $record->{$key} ?? $fallback->{$key} ?? '' );
				// Explicit zero masks the legacy value. Omitted fields survive partial imports.
				$product->update_meta_data( self::META . strtolower( $key ), $value ?: '0' );
			}
		}
	}

	private static function audience(): int {
		if ( ( is_admin() && ! wp_doing_ajax() ) || wp_doing_cron() ) {
			return 0;
		}
		if ( defined( 'REST_REQUEST' ) && REST_REQUEST && ! str_starts_with( $GLOBALS['wp']->query_vars['rest_route'] ?? '', '/wc/store/' ) ) {
			return 0;
		}
		return is_user_logged_in() ? 2 : 1;
	}

	private static function offer( $product ): ?array {
		$audience = self::audience();
		if ( ! $audience || ! $product->is_type( array( 'simple', 'variation' ) ) ) {
			return null;
		}
		$key = strtolower( self::prefix() );
		$public = self::amount( $product, $key . '1' );
		$member = 2 === $audience ? self::amount( $product, $key . '2' ) : '';
		$current = $member ?: $public;
		if ( '' === $current ) {
			return null;
		}
		// Listino 2 is authoritative even when it exceeds Listino 1.
		$discount = (float) $current < (float) $public;
		return array(
			'regular' => $discount ? $public : $current,
			'sale'    => $discount ? $current : '',
		);
	}

	public static function regular_price( $original, $product ) {
		return self::offer( $product )['regular'] ?? $original;
	}

	public static function sale_price( $original, $product ) {
		return self::offer( $product )['sale'] ?? $original;
	}

	public static function price( $original, $product ) {
		if ( $product->is_type( 'variable' ) && self::audience() ) {
			return $product->get_variation_price( 'min', false );
		}
		$offer = self::offer( $product );
		return $offer ? ( $offer['sale'] ?: $offer['regular'] ) : $original;
	}

	public static function on_sale( $original, $product ) {
		$offer = self::offer( $product );
		if ( ! $offer || '' === $offer['sale'] ) {
			return $offer ? false : $original;
		}
		// A sub-cent difference can still matter when buying multiple pieces.
		$regular = wc_get_price_to_display( $product, array( 'price' => $product->get_regular_price() ) );
		return round( $regular, wc_get_price_decimals() ) > round( wc_get_price_to_display( $product ), wc_get_price_decimals() );
	}

	public static function variation_hash( $hash ) {
		$hash['bricosat_listini'] = array( self::audience(), self::prefix() );
		return $hash;
	}

	// Native lookup prices are shared across users. Resolve the requested list only
	// for queries that actually sort/filter by price, without rewriting the catalog.
	private static function ranges_sql(): string {
		global $wpdb;
		$keys = $amounts = array();
		foreach ( 2 === self::audience() ? array( 2, 1 ) : array( 1 ) as $number ) {
			$key = strtolower( self::prefix() ) . $number;
			$fields = array();
			foreach ( array( self::META, self::LEGACY ) as $namespace ) {
				$quoted = $wpdb->prepare( '%s', $namespace . $key );
				$keys[] = $quoted;
				$fields[] = "MAX(CASE WHEN meta_key = $quoted THEN meta_value END)";
			}
			$value = 'COALESCE(' . implode( ',', $fields ) . ')';
			$amounts[] = "CASE WHEN $value REGEXP '^[0-9]+([.,][0-9]+)?$' THEN NULLIF(CAST(REPLACE($value, ',', '.') AS DECIMAL(24,8)), 0) END";
		}
		$amount = 'COALESCE(' . implode( ',', $amounts ) . ', NULL)';
		$keys = implode( ',', $keys );
		// WooCommerce lists a variable product using the range of its visible children.
		return "SELECT IF(p.post_type='product_variation',p.post_parent,p.ID) AS catalog_id,
			MIN(COALESCE(d.amount,v.min_price)) AS low_price, MAX(COALESCE(d.amount,v.max_price)) AS high_price
			FROM {$wpdb->posts} p
			LEFT JOIN (SELECT post_id, $amount AS amount FROM {$wpdb->postmeta}
				WHERE meta_key IN ($keys) GROUP BY post_id) d ON d.post_id=p.ID
			LEFT JOIN {$wpdb->wc_product_meta_lookup} v ON v.product_id=p.ID
			WHERE p.post_status='publish' AND (p.post_type='product_variation' OR (p.post_type='product' AND d.amount IS NOT NULL))
			GROUP BY catalog_id";
	}

	public static function price_query( $clauses ) {
		$prices = $clauses['where'] . ' ' . $clauses['orderby'];
		if ( ! preg_match( '/\bwc_product_meta_lookup\.(min|max)_price\b/', $prices )
			|| ! str_contains( $clauses['join'], ' wc_product_meta_lookup ' ) || ! self::audience() ) {
			return $clauses;
		}
		$clauses['join'] .= ' LEFT JOIN (' . self::ranges_sql() . ') bri_prices ON bri_prices.catalog_id = wc_product_meta_lookup.product_id ';
		foreach ( array( 'where', 'orderby' ) as $part ) {
			$clauses[ $part ] = strtr( $clauses[ $part ], array(
				'wc_product_meta_lookup.min_price' => 'COALESCE(bri_prices.low_price,wc_product_meta_lookup.min_price)',
				'wc_product_meta_lookup.max_price' => 'COALESCE(bri_prices.high_price,wc_product_meta_lookup.max_price)',
			) );
		}
		return $clauses;
	}

	public static function widget_range( $sql ) {
		global $wpdb;
		$from = "FROM {$wpdb->wc_product_meta_lookup}";
		if ( ! self::audience() || ! str_contains( $sql, $from ) || ! str_contains( $sql, 'min( min_price )' ) || ! str_contains( $sql, 'MAX( max_price )' ) ) {
			return $sql;
		}
		return strtr( $sql, array(
			$from => $from . ' LEFT JOIN (' . self::ranges_sql() . ') bri_prices ON bri_prices.catalog_id = product_id ',
			'min( min_price )' => 'MIN(COALESCE(bri_prices.low_price,min_price))',
			'MAX( max_price )' => 'MAX(COALESCE(bri_prices.high_price,max_price))',
		) );
	}

	private static function show_invitation(): bool {
		return function_exists( 'wc_get_page_id' ) && 1 === self::audience() && 'yes' === get_option( 'woocommerce_enable_myaccount_registration' )
			&& wc_get_page_id( 'myaccount' ) > 0;
	}

	public static function registration_styles(): void {
		if ( self::show_invitation() ) {
			wp_enqueue_style( 'bricosat-listini', plugins_url( 'registration.css', __FILE__ ), array(), '1.1.0' );
		}
	}

	private static function invitation( string $context, \WC_Product $product ): string {
		if ( ! self::show_invitation() ) {
			return '';
		}
		$url = Product_Return::registration_url( $product, 'table' === $context );
		$suffix = 'table' === $context ? 'per gli sconti' : 'per vedere i prezzi scontati';
		return sprintf(
			'<span class="bri-register bri-register-%s"><a href="%s" rel="nofollow"><strong>Registrati</strong> %s</a></span>',
			esc_attr( $context ), esc_url( $url ), esc_html( $suffix )
		);
	}

	// Keep links outside the price markup used by feeds, structured data and cart totals.
	public static function after_price( $template ): void {
		global $product;
		if ( ! in_array( $template, array( 'single-product/price.php', 'loop/price.php' ), true )
			|| ! $product instanceof \WC_Product || is_user_logged_in() || '' === $product->get_price() ) {
			return;
		}
		echo wp_kses_post( self::invitation( 'loop/price.php' === $template ? 'card' : 'single', $product ) );
	}

	public static function total_html( $html, $product, $quantity, $surcharge, $total ) {
		if ( ! is_user_logged_in() ) {
			return $html . self::invitation( 'table', $product );
		}
		$offer = self::offer( $product );
		if ( ! $offer || '' === $offer['sale'] ) {
			return $html;
		}
		$regular = wc_get_price_to_display( $product, array(
			'qty'   => $quantity,
			'price' => (float) $offer['regular'] + $surcharge,
		) );
		return round( $regular, wc_get_price_decimals() ) > round( $total, wc_get_price_decimals() )
			? wc_format_sale_price( $regular, $total ) : $html;
	}

	private static function cart_prices( $cart ): array {
		$prices = array();
		foreach ( $cart->get_cart_contents() as $key => $line ) {
			$prices[ $key ] = $line['data']->get_price();
		}
		return $prices;
	}

	public static function refresh_cart( $cart ): void {
		if ( WC()->session && ! $cart->is_empty() && WC()->session->get( self::SESSION ) !== self::cart_prices( $cart ) ) {
			$cart->calculate_totals();
		}
	}

	public static function remember_cart( $cart ): void {
		if ( WC()->session && ! $cart->is_empty() ) {
			WC()->session->set( self::SESSION, self::cart_prices( $cart ) );
		}
	}

	public static function private_page(): void {
		if ( is_user_logged_in() ) {
			if ( ! defined( 'DONOTCACHEPAGE' ) ) {
				define( 'DONOTCACHEPAGE', true );
			}
			nocache_headers();
		}
	}
}

Prices::init();
