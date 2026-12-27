<?php
namespace CVM\Police;

use CVM\Checkin\Service as Checkin;
use CVM\Installer;
use CVM\Settings;
use CVM\Util;
use CVM\Vault;

defined( 'ABSPATH' ) || exit;

final class Module {

	public static function init(): void {
		add_action( 'rest_api_init', array( Rest::class, 'register' ) );
		add_action( 'cvm_tick', array( Service::class, 'tick' ) );
		add_action( 'cvm_tick', array( \CVM\Motourist\Service::class, 'tick' ) );
		add_action( 'cvm_daily_tasks', array( Service::class, 'tables_monthly' ) );
		add_action( 'admin_post_cvm_receipt', array( self::class, 'download' ) );
	}

	/** @return array<string,array<string,mixed>> */
	public static function schema(): array {
		return array(
			'police.mode' => array( 'type' => 'select', 'default' => 'manual', 'options' => array( 'manual' => 'Invio io con un clic', 'auto' => 'Automatico dal giorno di arrivo' ), 'label' => 'Invio a Polizia e Comune', 'help' => 'In automatico parte dopo l\'orario di check-in, e solo se l\'ospite ha dato i dati e tu hai accettato i documenti.' ),
			'police.user' => array( 'type' => 'text', 'default' => '', 'label' => 'Utente di Alloggiati Web' ),
		);
	}

	/** Un PDF, o tutte le ricevute di un anno in un archivio zip. */
	public static function download(): void {
		check_admin_referer( 'cvm_receipt' );
		if ( ! current_user_can( Installer::CAP_MANAGE ) || ! Vault::open() ) {
			wp_die( 'Apri prima l\'archivio protetto con il codice dell\'authenticator.', 403 );
		}
		$day  = isset( $_GET['day'] ) ? sanitize_text_field( wp_unslash( $_GET['day'] ) ) : '';
		$year = isset( $_GET['year'] ) ? absint( $_GET['year'] ) : 0;
		if ( Util::is_date( $day ) ) {
			$data = Receipts::pdf( $day );
			$name = "ricevuta-alloggiati-{$day}.pdf";
			$type = 'application/pdf';
		} else {
			$tmp = (string) tempnam( get_temp_dir(), 'cvm' );
			$zip = new \ZipArchive();
			$zip->open( $tmp, \ZipArchive::OVERWRITE | \ZipArchive::CREATE );
			foreach ( array_keys( Receipts::all() ) as $d ) {
				if ( str_starts_with( $d, $year . '-' ) ) {
					$zip->addFromString( "ricevuta-alloggiati-{$d}.pdf", Receipts::pdf( $d ) );
				}
			}
			$zip->close();
			$data = is_file( $tmp ) ? (string) file_get_contents( $tmp ) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions
			wp_delete_file( $tmp );
			$name = "ricevute-alloggiati-{$year}.zip";
			$type = 'application/zip';
		}
		if ( '' === $data ) {
			wp_die( 'Ricevuta non trovata o non leggibile.', 404 );
		}
		\CVM\Log::info( 'vault', 'Ricevuta scaricata', array( 'file' => $name, 'utente' => wp_get_current_user()->user_login ) );
		nocache_headers();
		header( 'Content-Type: ' . $type );
		header( 'X-Content-Type-Options: nosniff' );
		header( 'Content-Disposition: attachment; filename="' . $name . '"' );
		header( 'Content-Length: ' . strlen( $data ) );
		echo $data; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		exit;
	}

	/** @return array<int,array{type:string,text:string,link?:string}> */
	public static function health(): array {
		$out = array();
		$url = admin_url( 'admin.php?page=cvm-checkin' );
		if ( ! Vault::configured() ) {
			$out[] = array( 'type' => 'warning', 'text' => 'Archivio protetto: attiva l\'app authenticator per vedere dati degli ospiti e ricevute.', 'link' => $url );
		}
		if ( ! Client::configured() ) {
			$out[] = array( 'type' => 'info', 'text' => 'Alloggiati Web da collegare: finché manca, continua a inviare le schedine come fai ora.', 'link' => $url . '&tab=collegamenti' );
			return $out;
		}
		foreach ( \CVM\GoLive::live() ? Service::arrivals( 2, 1 ) : array() as $b ) {
			$s = Checkin::state( $b );
			$t = Service::status( $s['row'] );
			if ( ! $s['submitted'] && ( 'smoobu' === $b['source'] || \CVM\Checkin\Module::elsewhere( (int) $b['id'] ) ) ) {
				continue; // Ha fatto il check-in altrove, per esempio con MyVikey.
			}
			if ( ! Service::is_test( $b ) && $b['arrival'] <= Util::today() && ! in_array( $t, array( 'sent', 'manual', 'sending' ), true ) ) {
				$out[] = array( 'type' => 'error', 'text' => 'Schedina per la Polizia, arrivo del ' . Util::format_date_it( (string) $b['arrival'], false ) . ': ' . mb_strtolower( Service::LABELS[ $t ] ) . '.', 'link' => $url );
			}
		}
		if ( \CVM\GoLive::live() && ( ! \CVM\Motourist\Client::configured() || \CVM\Motourist\Certification::sandbox() ) ) {
			foreach ( Service::arrivals( 0, 5 ) as $b ) {
				if ( ! Service::is_test( $b ) && ! \CVM\Checkin\Module::elsewhere( (int) $b['id'] ) ) {
					$out[] = array( 'type' => 'warning', 'text' => 'Motourist da collegare prima dell\'arrivo del ' . Util::format_date_it( (string) $b['arrival'], false ) . ': senza, il Comune non riceve i dati.', 'link' => $url . '&tab=collegamenti' );
					break;
				}
			}
		}
		$old = array_filter( Receipts::missing(), static fn( $d ) => $d < Util::add_days( Util::today(), -2 ) );
		if ( $old ) {
			$out[] = array( 'type' => 'warning', 'text' => sprintf( 'Mancano %d ricevute di Alloggiati Web: il portale le tiene solo 30 giorni.', count( $old ) ), 'link' => $url . '&tab=ricevute' );
		}
		return $out;
	}
}
