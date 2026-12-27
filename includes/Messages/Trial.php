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
				$x     = Templates::fill( (string) Settings::get( "messages.{$what}_{$b['lang']}", '' ), array_filter( Templates::vars( $b, $b['lang'] ), static fn( $v ) => '' !== $v ) + Templates::sample( $b['lang'] ) );
				$out[] = array( 'from' => 'host', 'text' => $x['body'], 'note' => $t['label'] . ( 'auto' === $mode ? ', parte da solo' : ', aspetta la tua approvazione' ) . ( $x['missing'] ? '. Manca: ' . implode( ', ', $x['missing'] ) : '' ) );
				$hist[] = array( 'from' => 'host', 'text' => $x['body'] );
			}
		} else {
			$out[]  = array( 'from' => 'guest', 'text' => $what, 'note' => 'Ospite' );
			$hist[] = array( 'from' => 'guest', 'text' => $what );
			$r      = Assistant::judge( $b, array_slice( $hist, -12 ) );
			$auto   = Assistant::sends( $r );
			if ( $auto ) {
				$r['reply'] = Assistant::sign( $r['reply'], $b, $hist );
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
