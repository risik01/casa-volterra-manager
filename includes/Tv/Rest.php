<?php
namespace CVM\Tv;

defined( 'ABSPATH' ) || exit;

final class Rest {

	public static function register(): void {
		register_rest_route(
			'cvm/v1',
			'/admin/tv',
			array(
				'methods'             => 'POST',
				'callback'            => array( self::class, 'run' ),
				// Accende e spegne plugin: serve chi può farlo in WordPress.
				'permission_callback' => static fn(): bool => current_user_can( 'activate_plugins' ) && current_user_can( 'manage_options' ),
			)
		);
	}

	/** @return \WP_REST_Response|\WP_Error */
	public static function run( \WP_REST_Request $req ) {
		$do = (string) $req->get_param( 'do' );
		if ( 'photo' === $do ) {
			$p = Service::photo();
			return $p['bad'] ? self::error( 'Non tutto risponde: ' . implode( '; ', $p['bad'] ) ) : self::ok( 'Fotografia fatta: ' . count( $p['probes'] ) . ' controlli.' );
		}
		if ( 'check' === $do ) {
			$c = Service::check();
			return self::ok( $c['ok'] ? 'Tutto uguale.' : 'Ci sono differenze: guarda la tabella.', array( 'same' => $c['ok'] ) );
		}
		if ( 'new' === $do ) {
			$busy = Service::busy();
			if ( '' !== $busy && ! $req->get_param( 'force' ) ) {
				return new \WP_Error( 'cvm_busy', $busy, array( 'status' => 409 ) );
			}
			$e = Service::to_new();
			return '' === $e ? self::ok( 'Passaggio fatto.' ) : self::error( $e );
		}
		if ( 'source-plugin' === $do || 'source-smoobu' === $do ) {
			$e = Source::set( 'source-plugin' === $do );
			return '' === $e ? self::ok( 'source-plugin' === $do ? 'Ora la TV prende gli ospiti da qui.' : 'La TV torna a leggere Smoobu.' ) : self::error( $e );
		}
		if ( 'old' === $do ) {
			$e = Service::to_old();
			return '' === $e ? self::ok( 'Tornato al vecchio plugin.' ) : self::error( $e );
		}
		return self::error( 'Azione sconosciuta.', 400 );
	}

	/** @param array<string,mixed> $more */
	private static function ok( string $m, array $more = array() ): \WP_REST_Response {
		return new \WP_REST_Response( array( 'ok' => true, 'message' => $m ) + $more );
	}

	private static function error( string $m, int $s = 422 ): \WP_Error {
		return new \WP_Error( 'cvm_error', $m, array( 'status' => $s ) );
	}
}
