<?php

namespace Bricosat\Listini;

defined( 'ABSPATH' ) || exit;

final class Product_Return {
	private const FIELD = 'bri_product';

	public static function init(): void {
		add_action( 'woocommerce_login_form_start', array( self::class, 'form_field' ) );
		add_action( 'woocommerce_register_form_start', array( self::class, 'form_field' ) );
		add_filter( 'woocommerce_login_redirect', array( self::class, 'destination' ) );
		add_filter( 'woocommerce_registration_redirect', array( self::class, 'destination' ) );
	}

	public static function registration_url( \WC_Product $product, bool $table ): string {
		$id = $product->is_type( 'variation' ) ? $product->get_parent_id() : $product->get_id();
		if ( $table && is_callable( array( 'Evoklima_00_Product_Groups', 'cart_group_id' ) ) ) {
			$id = \Evoklima_00_Product_Groups::cart_group_id( $id ) ?: $id;
		}
		return add_query_arg(
			array( 'action' => 'register', self::FIELD => $id ),
			wc_get_page_permalink( 'myaccount' )
		);
	}

	private static function public_product( $value ): int {
		if ( ! is_scalar( $value ) || ! ctype_digit( (string) $value ) || (int) $value < 1 ) {
			return 0;
		}
		$post = get_post( (int) $value );
		return $post && 'product' === $post->post_type && 'publish' === $post->post_status && '' === $post->post_password
			? $post->ID : 0;
	}

	public static function form_field(): void {
		if ( is_user_logged_in() || is_checkout() ) {
			return;
		}
		if ( is_product() ) {
			// Woodmart's login sidebar can submit straight from a product page.
			$id = get_queried_object_id();
		} elseif ( is_account_page() && ! is_wc_endpoint_url() ) {
			// Woodmart posts to a different URL per tab. Keep the ID on validation errors.
			$id = $_POST[ self::FIELD ] ?? $_GET[ self::FIELD ] ?? null;
			if ( null === $id && wp_get_referer() ) {
				$id = url_to_postid( wp_get_referer() );
			}
		} else {
			return;
		}
		$id = self::public_product( $id );
		if ( $id ) {
			printf( '<input type="hidden" name="%s" value="%d">', esc_attr( self::FIELD ), $id );
		}
	}

	public static function destination( $default ) {
		// WooCommerce calls these filters after successful authentication, before the main query.
		$id = self::public_product( $_POST[ self::FIELD ] ?? null );
		return $id ? ( get_permalink( $id ) ?: $default ) : $default;
	}
}
