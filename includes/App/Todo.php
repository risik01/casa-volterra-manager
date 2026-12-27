<?php
namespace CVM\App;

use CVM\Checkin\Module as CheckinModule;
use CVM\Checkin\Service as Checkin;
use CVM\Messages\Templates;
use CVM\Modules;
use CVM\Motourist\Client as Comune;
use CVM\Motourist\Service as Motourist;
use CVM\Police\Client as Questura;
use CVM\Police\Service as Police;
use CVM\Repo\Messages;
use CVM\Settings;
use CVM\Util;
use CVM\Admin\Admin;

defined( 'ABSPATH' ) || exit;

/** Tutto il percorso di un ospite, passo per passo: che cosa è fatto, che cosa manca e a chi tocca. */
final class Todo {

	/** @param array<string,mixed> $b @return array<int,array{done:bool,who:string,text:string,sub:string,bad:bool}> */
	public static function of( array $b ): array {
		if ( 'confirmed' !== $b['status'] || ! Modules::enabled( 'checkin' ) ) {
			return array();
		}
		$id    = (int) $b['id'];
		$s     = Checkin::state( $b );
		$row   = $s['row'];
		$t     = Util::today();
		$else  = CheckinModule::elsewhere( $id ) && ! $s['submitted'];
		$out   = array();
		$add   = static function ( bool $done, string $who, string $text, string $sub = '', bool $bad = false ) use ( &$out ): void {
			$out[] = array( 'done' => $done, 'who' => $done ? '' : $who, 'text' => $text, 'sub' => $sub, 'bad' => ! $done && $bad );
		};
		$at    = static fn( $x ): string => $x ? Admin::format_dt( (string) $x ) : '';
		$near  = $b['arrival'] <= Util::add_days( $t, 2 );
		$sent  = array();
		foreach ( Modules::enabled( 'messages' ) ? Messages::for_booking( $id ) : array() as $m ) {
			if ( 'sent' === $m['status'] && 'guest' !== $m['direction'] ) { // Anche scritto a mano, se c'è il link.
				$sent[ str_contains( (string) $m['body'], 'cvm_checkin=' ) && ! isset( Templates::defaults()[ $m['template'] ] ) ? 'mano' : (string) $m['template'] ] = (string) $m['message_at'];
			}
		}
		if ( $else ) {
			$add( true, '', 'Check-in, documenti e invii', 'Fatti con un altro servizio' );
		} else {
			$ask = array_intersect_key( $sent, array_flip( array( 'documents', 'documents2', 'documents3', 'switch', 'confirm', 'mano' ) ) );
			$tpl = Templates::defaults();
			$add( (bool) $ask || $s['submitted'], 'automatico', 'Invito al check-in', $ask ? ( $tpl[ array_key_last( $ask ) ]['label'] ?? 'Link mandato' ) . ', ' . $at( end( $ask ) ) : ( $s['submitted'] ? '' : 'Parte da solo con i messaggi programmati' ) );
			$add( $s['submitted'], 'ospite', 'Dati delle persone', $s['submitted'] ? 'Compilati il ' . $at( $row['submitted_at'] ) : '', $near );
			$add( $s['docs'], 'ospite', 'Foto del documento', '', $near );
			if ( Settings::get( 'checkin.tax_enabled', true ) ) {
				$add( $s['submitted'] && $s['left'] < 0.01, 'ospite', 'Tassa di soggiorno', $s['left'] >= 0.01 ? 'Mancano ' . Util::money( $s['left'] ) : ( $s['paid'] > 0 ? 'Pagata: ' . Util::money( $s['paid'] ) : '' ), $near );
			}
			if ( ! $s['contract'] ) {
				$add( false, 'ospite', 'Contratto da firmare', '', $near );
			}
			if ( Settings::get( 'checkin.require_id', true ) ) {
				$add( $s['identified'], $s['review'] ? 'tu' : 'dopo', 'Documenti accettati da te', $s['identified'] ? $at( $row['identified_at'] ) : '', $s['review'] );
			}
			$add( ! empty( $row['info_at'] ), 'automatico', 'Informazioni per entrare', empty( $row['info_at'] ) ? ( $s['ready'] ? '' : 'Partono quando il check-in è completo' ) : 'Inviate il ' . $at( $row['info_at'] ), $s['ready'] && $b['arrival'] <= $t );
			foreach ( Modules::enabled( 'compliance' ) ? self::offices( $b, $s ) : array() as $o ) {
				if ( $o['on'] ) {
					$add( $o['ok'], $o['bad'] ? 'tu' : ( $s['ready'] ? 'automatico' : 'dopo' ), $o['name'], $o['sub'], $o['bad'] );
				}
			}
		}
		return $out;
	}

	/** Polizia e Comune. @param array<string,mixed> $b @param array<string,mixed> $s @return array<int,array<string,mixed>> */
	public static function offices( array $b, array $s ): array {
		$out = array();
		foreach ( array( 'police' => array( 'Schedina alla Polizia', Questura::configured(), Police::status( $s['row'] ), Police::LABELS, 'police' ), 'stat' => array( 'Dati al Comune', Comune::configured(), Motourist::status( $b, $s['row'] ), Motourist::LABELS, 'stat' ) ) as $k => [ $name, $on, $st, $labels, $c ] ) {
			$ok  = in_array( $st, array( 'sent', 'manual' ), true );
			$bad = in_array( $st, array( 'error', 'partial', 'uncertain', 'stale' ), true ) || ( '' === $st && $s['ready'] && $b['arrival'] < Util::today() );
			$sub = $ok ? $labels[ $st ] . ( empty( $s['row'][ $c . '_at' ] ) ? '' : ' il ' . Admin::format_dt( (string) $s['row'][ $c . '_at' ] ) ) : ( '' === $st ? ( $s['ready'] ? ( $b['arrival'] > Util::today() ? 'Parte da sola il giorno di arrivo' : 'Parte da sola dopo le ' . Settings::get( 'property.checkin_time', '15:00' ) ) : 'Dopo il check-in' ) : $labels[ $st ] );
			$out[] = array( 'key' => $k, 'name' => $name, 'on' => $on, 'ok' => $ok, 'bad' => $bad, 'sub' => $sub, 'note' => $ok || '' === $st ? '' : (string) ( $s['row'][ $c . '_note' ] ?? '' ), 'can' => 'police' === $k ? '' === Police::blocker( $b, $s ) : '' === Motourist::blocker( $b, $s ) );
		}
		return $out;
	}
}
