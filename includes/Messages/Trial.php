<?php
namespace CVM\Messages;

use CVM\Settings;
use CVM\Util;

defined( 'ABSPATH' ) || exit;

/**
 * Giro completo di prova: un ospite inventato di Booking.com e uno di Airbnb, dalla prenotazione al dopo partenza.
 * Testi, impostazioni e assistente sono quelli veri; non si salva e non parte niente.
 */
final class Trial {

	private const KEY = 'cvm_giro_';

	private const GUESTS = array(
		'booking' => array( 'first_name' => 'Anna', 'last_name' => 'Prova', 'lang' => 'it' ),
		'airbnb'  => array( 'first_name' => 'Emma', 'last_name' => 'Test', 'lang' => 'en' ),
	);

	/** Giorni dall'arrivo a oggi (negativo = manca ancora), tipo, modello oppure domanda dell'ospite. */
	private const STEPS = array(
		'booking' => array(
			array( -20, 'auto', 'confirm' ),
			array( -19, 'guest', 'Buongiorno, arriviamo in auto. Dove possiamo parcheggiare?' ),
			array( -10, 'guest', 'Ci fate un piccolo sconto sul prezzo?' ),
			array( -7, 'auto', 'documents' ),
			array( -6, 'auto', 'completed' ),
			array( -5, 'auto', 'info' ),
			array( 1, 'guest', 'Buonasera, come si accende il piano cottura?' ),
			array( 1, 'guest', 'Aiuto, siamo rimasti chiusi fuori di casa!' ),
			array( 2, 'auto', 'checkout' ),
			array( 4, 'guest', 'Grazie di tutto! Credo di aver dimenticato un caricabatterie in camera.' ),
			array( 4, 'auto', 'thanks' ),
		),
		'airbnb'  => array(
			array( -20, 'auto', 'confirm' ),
			array( -12, 'guest', 'Hi! What time can we check in, and how do we get the keys?' ),
			array( -3, 'auto', 'documents2' ),
			array( -2, 'auto', 'info' ),
			array( 1, 'guest', 'Hello, can you recommend a good place for dinner nearby?' ),
			array( 2, 'auto', 'checkout' ),
			array( 4, 'guest', 'We are back home. We had a wonderful stay, thank you!' ),
		),
	);

	/** @param array<string,mixed> $b @return array{body:string,missing:string[]} */
	private static function render( string $key, array $b ): array {
		return Templates::fill( (string) Settings::get( "messages.{$key}_{$b['lang']}", '' ), array_filter( Templates::vars( $b, $b['lang'] ), static fn( $v ) => '' !== $v ) + Templates::sample( $b['lang'] ) );
	}

	/** Il giro sposta il soggiorno rispetto a oggi: i messaggi già mandati si riscrivono con le date di questo passo. @param array<int,array<string,string>> $hist @param array<string,mixed> $b @return array<int,array{from:string,text:string}> */
	private static function history( array $hist, array $b ): array {
		return array_map( static fn( $m ) => array( 'from' => $m['from'], 'text' => isset( $m['tpl'] ) ? self::render( $m['tpl'], $b )['body'] : $m['text'] ), $hist );
	}

	/** @param array<string,mixed> $b @return array<string,string> */
	private static function dates( array $b, string $channel ): array {
		$in  = Util::add_days( Util::today(), -self::STEPS[ $channel ][0][0] );
		$new = Templates::vars( array( 'arrival' => $in, 'departure' => Util::add_days( $in, 3 ) ) + $b, $b['lang'] );
		$old = Templates::vars( $b, $b['lang'] );
		return array( $old['arrival'] => $new['arrival'], $old['departure'] => $new['departure'] );
	}

	/** @return array{done:bool,label:string,items:array<int,array{from:string,text:string,note:string}>} */
	public static function step( string $channel, int $n ): array {
		$channel = isset( self::STEPS[ $channel ] ) ? $channel : 'booking';
		$key     = self::KEY . get_current_user_id() . '_' . $channel;
		$hist    = $n ? (array) get_transient( $key ) : array();
		[ $day, $kind, $what ] = self::STEPS[ $channel ][ $n ] ?? array( 0, '', '' );
		if ( '' === $kind ) {
			return array( 'done' => true, 'label' => '', 'items' => array() );
		}
		$in  = Util::add_days( Util::today(), -$day );
		$b   = self::GUESTS[ $channel ] + array( 'id' => 0, 'channel' => $channel, 'arrival' => $in, 'departure' => Util::add_days( $in, 3 ), 'adults' => 2, 'children' => 0, 'status' => 'confirmed' );
		$out = array();
		if ( 'auto' === $kind ) {
			$t    = Templates::defaults()[ $what ];
			$mode = in_array( $t['anchor'], array( 'accepted' ), true ) ? 'auto' : (string) Settings::get( "messages.{$what}_mode", 'suggest' );
			if ( 'off' === $mode ) {
				$out[] = array( 'from' => 'internalnote', 'text' => '"' . $t['label'] . '" è spento: non parte.', 'note' => '' );
			} else {
				$x     = self::render( $what, $b );
				$show  = strtr( $x['body'], self::dates( $b, $channel ) ); // Sullo schermo le date restano ferme.
				$out[] = array( 'from' => 'host', 'text' => $show, 'note' => $t['label'] . ( 'auto' === $mode ? ', parte da solo' : ', aspetta la tua approvazione' ) . ( $x['missing'] ? '. Manca: ' . implode( ', ', $x['missing'] ) : '' ) );
				$hist[] = array( 'from' => 'host', 'tpl' => $what );
			}
		} else {
			$out[]  = array( 'from' => 'guest', 'text' => $what, 'note' => 'Ospite' );
			$hist[] = array( 'from' => 'guest', 'text' => $what );
			$r      = Assistant::judge( $b, array_slice( self::history( $hist, $b ), -12 ) );
			$auto   = Assistant::sends( $r );
			if ( $auto ) {
				$r['reply'] = Assistant::sign( $r['reply'], $b, self::history( $hist, $b ) );
			}
			if ( '' !== $r['reply'] ) {
				$out[] = array( 'from' => $auto ? 'host' : 'internalnote', 'text' => $r['reply'], 'note' => $auto ? 'Assistente, risposta inviata da sola' : 'Bozza per te, non inviata: ' . ( $r['reason'] ?: 'decidi tu' ) );
				if ( $auto ) {
					$hist[] = array( 'from' => 'host', 'text' => $r['reply'] );
				}
			} else {
				$out[] = array( 'from' => 'internalnote', 'text' => ( 'none' === $r['action'] ? 'Non serve rispondere. ' : 'Avvisa te sul telefono. ' ) . $r['reason'], 'note' => $r['urgent'] ? 'Urgente' : '' );
			}
		}
		set_transient( $key, $hist, HOUR_IN_SECONDS );
		$label = $day < 0 ? ( -1 === $day ? 'Il giorno prima dell\'arrivo' : -$day . ' giorni prima dell\'arrivo' ) : ( $day < 3 ? 'In casa' : 'Dopo la partenza' );
		return array( 'done' => ! isset( self::STEPS[ $channel ][ $n + 1 ] ), 'label' => $label, 'items' => $out );
	}
}
