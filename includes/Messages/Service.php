<?php
namespace CVM\Messages;

use CVM\Channels\Beds24Adapter;
use CVM\Direct\Mailer;
use CVM\GoLive;
use CVM\Log;
use CVM\Modules;
use CVM\Repo\Bookings;
use CVM\Repo\Messages;
use CVM\Settings;
use CVM\Util;

defined( 'ABSPATH' ) || exit;

/**
 * Lettura dai portali, invio e messaggi automatici.
 */
final class Service {

	public const STATE = 'cvm_messages_state';
	/** Un messaggio programmato che ha più di un giorno di ritardo non si manda più. */
	private const GRACE = DAY_IN_SECONDS;

	/** Oltre questo tempo un messaggio dell'ospite è storia: niente avviso. È lo stesso arco del giro di controllo. */
	private const OLD = 3 * DAY_IN_SECONDS;
	/** Limite di sicurezza per ogni giro automatico. */
	private const MAX_PER_RUN = 10;

	/**
	 * Da dove si scrive a questo ospite: portale, email, oppure null.
	 *
	 * @param array<string,mixed> $b
	 */
	public static function route( array $b ): ?string {
		if ( 'block' === $b['status'] ) {
			return null;
		}
		if ( 'beds24' === $b['source'] && in_array( $b['channel'], array( 'airbnb', 'booking', 'vrbo' ), true ) && '' !== (string) $b['external_id'] && Modules::enabled( 'beds24' ) && ! self::calendar_only( $b ) ) {
			return 'portal';
		}
		return is_email( (string) $b['email'] ) ? 'email' : null;
	}

	/**
	 * Prenotazione che Beds24 ha letto da un calendario (iCal) e non da un collegamento diretto:
	 * di lì passano solo le date, i messaggi no.
	 *
	 * @param array<string,mixed> $b
	 */
	public static function calendar_only( array $b ): bool {
		if ( 'beds24' !== ( $b['source'] ?? '' ) ) {
			return false;
		}
		$raw = $b['raw'] ?? array();
		$raw = is_array( $raw ) ? $raw : (array) json_decode( (string) $raw, true );
		$src = '';
		foreach ( array( 'channel', 'apiSource', 'referer' ) as $k ) {
			$src .= ' ' . ( is_scalar( $raw[ $k ] ?? null ) ? strtolower( (string) $raw[ $k ] ) : '' );
		}
		// Il riferimento di una riga di calendario è fatto di numero, date e nome: quello di un portale è un codice.
		return str_contains( $src, 'ical' ) || 1 === preg_match( '/^\d+-\d{4}-\d{2}-\d{2}-\d{4}-\d{2}-\d{2}(-|$)/', (string) ( $b['channel_ref'] ?? '' ) );
	}

	/**
	 * Perché da qui non si può scrivere, in parole semplici. Vuoto se si può.
	 *
	 * @param array<string,mixed> $b
	 */
	public static function why_not( array $b ): string {
		if ( null !== self::route( $b ) ) {
			return '';
		}
		if ( self::calendar_only( $b ) ) {
			return sprintf( '%1$s è collegato solo con il calendario: i messaggi di questo ospite restano nell\'app di %1$s. Qui arriveranno quando %1$s sarà collegato direttamente a Beds24.', \CVM\Channels::label( (string) $b['channel'] ) );
		}
		return 'Da qui non si può scrivere a questo ospite: non arriva da un portale collegato e manca l\'email.';
	}

	/* ---------- Lettura ---------- */

	/**
	 * Tutti i messaggi recenti della struttura: il giro di controllo.
	 *
	 * @return array{read:int,new:int,error:string}
	 */
	public static function pull(): array {
		$out     = array( 'read' => 0, 'new' => 0, 'error' => '' );
		$adapter = Modules::enabled( 'beds24' ) ? Beds24Adapter::make() : null;
		if ( ! $adapter || ! $adapter->is_ready() ) {
			return $out;
		}
		$state   = (array) get_option( self::STATE, array() );
		$initial = empty( $state['initialized'] );
		try {
			$items = $adapter->fetch_messages( $initial ? 90 : 3 );
		} catch ( \Throwable $e ) {
			$out['error'] = $e->getMessage();
			Log::warning( 'messages', 'Messaggi non letti: ' . $e->getMessage() );
			update_option( self::STATE, array( 'error' => $out['error'] ) + $state, false );
			return $out;
		}
		$r                    = self::ingest( $items, $adapter->is_simulated() ? 'sim:' : '', $initial );
		$state['initialized'] = true;
		$state['last']        = Util::now_mysql();
		$state['waiting']     = $r['waiting'];
		$state['error']       = '';
		update_option( self::STATE, $state, false );
		return array( 'read' => $r['read'], 'new' => $r['new'], 'error' => '' );
	}

	/**
	 * La conversazione di una sola prenotazione, appena Beds24 avvisa: una chiamata e la notifica parte.
	 *
	 * @return array{read:int,new:int,waiting:bool,error:string}
	 */
	public static function pull_booking( string $beds24_id ): array {
		$out     = array( 'read' => 0, 'new' => 0, 'waiting' => false, 'error' => '' );
		$adapter = Modules::enabled( 'beds24' ) ? Beds24Adapter::make() : null;
		if ( ! $adapter || ! $adapter->is_ready() || '' === $beds24_id ) {
			return $out;
		}
		try {
			$items = $adapter->fetch_booking_messages( $beds24_id );
		} catch ( \Throwable $e ) {
			$out['error'] = $e->getMessage();
			Log::warning( 'messages', 'Messaggi non letti dopo l\'avviso di Beds24: ' . $e->getMessage() );
			return $out;
		}
		$state = (array) get_option( self::STATE, array() );
		// Prima del primo giro completo si legge in silenzio: sono messaggi vecchi.
		$r     = self::ingest( $items, $adapter->is_simulated() ? 'sim:' : '', empty( $state['initialized'] ) );
		return array( 'error' => '' ) + $r;
	}

	/**
	 * Mette da parte quello che è nuovo e avvisa. Si può chiamare due volte insieme: ogni messaggio entra una volta sola.
	 *
	 * @param array<int,array{id:string,booking_id:string,source:string,body:string,read:bool,time:string}> $items
	 * @return array{read:int,new:int,waiting:bool}
	 */
	private static function ingest( array $items, string $prefix, bool $initial ): array {
		$out   = array( 'read' => 0, 'new' => 0, 'waiting' => false );
		$known = array();
		foreach ( $items as $m ) {
			++$out['read'];
			$uid = 'beds24:' . $prefix . $m['booking_id'];
			if ( ! array_key_exists( $uid, $known ) ) {
				$known[ $uid ] = Bookings::find_by_uid( $uid );
			}
			$b = $known[ $uid ];
			if ( ! $b ) {
				$out['waiting'] = true; // La prenotazione arriva con la sincronizzazione: poi si rilegge.
				continue;
			}
			$key   = 'b24:' . $prefix . $m['id'];
			$guest = 'guest' === $m['source'];
			if ( Messages::find_by_dedupe( $key ) ) {
				continue;
			}
			// La conversazione di una prenotazione arriva intera, anche con i messaggi di settimane prima:
			// quelli entrano in archivio già letti, senza avvisi.
			$old = $guest && self::history( $m, (int) $b['id'], $items );
			if ( 'host' === $m['source'] ) {
				$echo = Messages::find_echo( (int) $b['id'], $m['body'] );
				if ( $echo ) {
					Messages::update( (int) $echo['id'], array( 'external_id' => $m['id'], 'status' => 'sent', 'error' => '' ) );
					// Una riga nascosta non serve: la prossima volta si riconosce dall'ID.
					continue;
				}
				if ( Messages::has_external( (int) $b['id'], $m['id'] ) ) {
					continue;
				}
			}
			$id = Messages::insert(
				array(
					'booking_id'  => (int) $b['id'],
					'external_id' => $m['id'],
					'dedupe'      => $key,
					'direction'   => $m['source'],
					'body'        => $m['body'],
					'status'      => $guest || 'system' === $m['source'] ? 'received' : 'sent',
					'is_read'     => ! $guest || $m['read'] || $old,
					'message_at'  => $m['time'],
				)
			);
			if ( ! $id ) {
				continue; // Lo ha appena messo da parte un altro giro: ha già avvisato lui.
			}
			++$out['new'];
			if ( $initial || $old ) {
				continue;
			}
			// Letto altrove, per esempio nell'app di Booking: se è di poco fa ti avviso lo stesso.
			if ( $guest && ( ! $m['read'] || Util::mysql_to_ts( (string) $m['time'] ) > time() - 6 * HOUR_IN_SECONDS ) ) {
				self::notify( $b, $m['body'] );
				do_action( 'cvm_message_received', $b, $m['body'] );
			} elseif ( 'host' === $m['source'] ) {
				// Risposta scritta dal portale (Pulse, app di Airbnb): la bozza dell'assistente non serve più.
				// I messaggi dell'ospite restano "da leggere" finché non li apri qui: meglio un avviso in più che uno perso.
				Assistant::drop( (int) $b['id'] );
			}
		}
		return $out;
	}

	/**
	 * Un messaggio dell'ospite che è già storia: scritto da più di tre giorni, oppure da più di due ore
	 * e seguito da una tua risposta. Succede quando Beds24 manda per la prima volta tutta la conversazione
	 * di una prenotazione: senza questo controllo ogni vecchio messaggio farebbe partire un avviso.
	 *
	 * @param array{id:string,booking_id:string,source:string,body:string,read:bool,time:string} $m
	 * @param array<int,array{id:string,booking_id:string,source:string,body:string,read:bool,time:string}> $items
	 */
	private static function history( array $m, int $booking_id, array $items ): bool {
		$at  = Util::mysql_to_ts( (string) $m['time'] );
		$age = time() - $at;
		if ( $age > self::OLD ) {
			return true;
		}
		if ( $age <= 2 * HOUR_IN_SECONDS ) {
			return false;
		}
		foreach ( $items as $o ) {
			if ( 'host' === $o['source'] && $o['booking_id'] === $m['booking_id'] && Util::mysql_to_ts( (string) $o['time'] ) > $at ) {
				return true;
			}
		}
		global $wpdb;
		return (bool) $wpdb->get_var( $wpdb->prepare( 'SELECT 1 FROM ' . Messages::table() . " WHERE booking_id = %d AND direction = 'host' AND status IN ('sent','unknown') AND message_at > %s LIMIT 1", $booking_id, (string) $m['time'] ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
	}

	/**
	 * Come arrivano i messaggi, portale per portale: quello che si vede nella scheda Portali.
	 *
	 * @return array{ready:bool,portals:array<string,array{label:string,direct:int,calendar:int,last:string}>,outside:array{n:int,until:string},webhook:int,live:array<string,mixed>,read:string,error:string}
	 */
	public static function status(): array {
		$today   = Util::today();
		$last    = Messages::last_guest_by_channel();
		$portals = array();
		foreach ( array( 'airbnb', 'booking', 'vrbo' ) as $ch ) {
			$portals[ $ch ] = array( 'label' => \CVM\Channels::label( $ch ), 'direct' => 0, 'calendar' => 0, 'last' => (string) ( $last[ $ch ] ?? '' ) );
		}
		$outside = array( 'n' => 0, 'until' => '' );
		// 66 giorni: per tanto tempo dopo la partenza un ospite di Booking.com può ancora scrivere.
		foreach ( Bookings::in_range( Util::add_days( $today, -66 ), Util::add_days( $today, 540 ) ) as $b ) {
			if ( ! isset( $portals[ $b['channel'] ] ) || 'confirmed' !== $b['status'] ) {
				continue;
			}
			if ( 'beds24' !== $b['source'] ) {
				++$outside['n'];
				$outside['until'] = max( $outside['until'], (string) $b['departure'] );
				continue;
			}
			++$portals[ $b['channel'] ][ self::calendar_only( $b ) ? 'calendar' : 'direct' ];
		}
		$state = (array) get_option( self::STATE, array() );
		return array(
			'ready'   => Modules::enabled( 'beds24' ) && Beds24Adapter::make()->is_ready(),
			'portals' => $portals,
			'outside' => $outside,
			'webhook' => (int) ( \CVM\Channels\Beds24Client::state()['webhook_confirmed'] ?? 0 ),
			'live'    => (array) get_option( \CVM\Live::STATE, array() ),
			'read'    => (string) ( $state['last'] ?? '' ),
			'error'   => (string) ( $state['error'] ?? '' ),
		);
	}

	/**
	 * @param array<string,mixed> $b
	 */
	private static function notify( array $b, string $body ): void {
		if ( ! Settings::get( 'messages.notify_email', true ) ) {
			return;
		}
		$name = trim( $b['first_name'] . ' ' . $b['last_name'] );
		Mailer::notice(
			'Nuovo messaggio da ' . ( '' !== $name ? $name : 'un ospite' ),
			array(
				\CVM\Channels::label( (string) $b['channel'] ) . ' · ' . Util::format_date_it( (string) $b['arrival'] ) . ' → ' . Util::format_date_it( (string) $b['departure'] ),
				'',
				$body,
				'',
				'Rispondi qui: ' . admin_url( 'admin.php?page=cvm-messages&booking=' . (int) $b['id'] ),
			),
			'message'
		);
	}

	public static function mark_read( int $booking_id ): void {
		$ids = Messages::mark_read( $booking_id );
		if ( ! $ids || ! Modules::enabled( 'beds24' ) ) {
			return;
		}
		try {
			Beds24Adapter::make()->mark_messages_read( $ids );
		} catch ( \Throwable $e ) {
			Log::warning( 'messages', 'Messaggi non segnati come letti sul portale: ' . $e->getMessage() );
		}
	}

	/* ---------- Invio ---------- */

	/**
	 * Risposta scritta a mano.
	 *
	 * @return array{ok:bool,id:int,error:string}
	 */
	public static function reply( array $b, string $body ): array {
		$id = Messages::insert(
			array(
				'booking_id' => (int) $b['id'],
				'dedupe'     => 'man:' . Util::uuid4(),
				'via'        => self::route( $b ) ?? 'portal',
				'body'       => $body,
				'status'     => 'draft',
				'is_read'    => 1,
				'template'   => 'manual',
			)
		);
		$r = self::send( $id );
		if ( $r['ok'] ) {
			Assistant::drop( (int) $b['id'] );
		}
		return $r + array( 'id' => $id );
	}

	/**
	 * @return array{ok:bool,error:string}
	 */
	public static function send( int $id ): array {
		$fail = static fn( string $e ): array => array( 'ok' => false, 'error' => $e );
		$m    = Messages::find( $id );
		$b    = $m ? Bookings::find( (int) $m['booking_id'] ) : null;
		if ( ! $m || ! $b ) {
			return $fail( 'Messaggio o prenotazione non trovati.' );
		}
		$route = self::route( $b );
		if ( null === $route ) {
			return $fail( 'Nessun modo per scrivere a questo ospite: manca il portale o un indirizzo email.' );
		}
		if ( 'manual' !== $m['template'] && ! GoLive::allows( $b ) ) {
			return $fail( GoLive::WHY );
		}
		if ( 'manual' !== $m['template'] && 'confirmed' !== $b['status'] ) {
			Messages::update( $id, array( 'status' => 'skipped', 'error' => 'La prenotazione non è più confermata.' ) );
			return $fail( 'La prenotazione non è più confermata: messaggio annullato.' );
		}
		if ( Assistant::TEMPLATE === $m['template'] && 'draft' === $m['status'] && Assistant::stale( $m ) ) {
			Messages::update( $id, array( 'status' => 'skipped' ) );
			return $fail( 'Nel frattempo la conversazione è andata avanti: bozza scartata, rileggi i messaggi.' );
		}
		if ( ! Messages::claim( $id, array( 'draft', 'failed', 'unknown' ) ) ) {
			return $fail( 'Messaggio già inviato o in corso di invio.' );
		}
		$ext = '';
		try {
			if ( 'portal' === $route ) {
				$ext = Beds24Adapter::make()->send_message( (string) $b['external_id'], (string) $m['body'] );
			} else {
				[ $re, $ref ] = \CVM\Mail\Box::last_of( (int) $b['id'] );
				if ( ! Mailer::letter( (string) $b['email'], '' !== $re ? $re : (string) Settings::get( 'property.name', 'Casa Volterra' ), (string) $m['body'], array(), '' !== $ref ? array( 'In-Reply-To: ' . $ref, 'References: ' . $ref ) : array() ) ) {
					throw new \RuntimeException( 'WordPress non è riuscito a inviare l\'email.' );
				}
			}
		} catch ( \Throwable $e ) {
			// Se la connessione cade non sappiamo se il messaggio è partito: mai ripetere da soli.
			$unsure = str_contains( $e->getMessage(), 'Connessione a Beds24' ) || preg_match( '/HTTP 5\d\d/', $e->getMessage() );
			Messages::update( $id, array( 'status' => $unsure ? 'unknown' : 'failed', 'via' => $route, 'error' => $e->getMessage() ) );
			Log::error( 'messages', 'Messaggio non inviato: ' . $e->getMessage(), array( 'id' => $id, 'booking_id' => (int) $b['id'] ) );
			return $fail( $e->getMessage() );
		}
		Messages::update(
			$id,
			array(
				'status'      => 'sent',
				'via'         => $route,
				'external_id' => $ext,
				'message_at'  => Util::now_mysql(),
				'error'       => '',
			)
		);
		Log::info( 'messages', 'Messaggio inviato', array( 'id' => $id, 'booking_id' => (int) $b['id'], 'template' => $m['template'], 'via' => $route ) );
		return array( 'ok' => true, 'error' => '' );
	}

	/**
	 * Manda subito un modello, nella lingua dell'ospite. Lo decide chi gestisce: non dipende dall'interruttore generale.
	 *
	 * @param array<string,mixed> $b
	 * @return array{ok:bool,error:string}
	 */
	public static function send_template( string $key, array $b, string $lang ): array {
		if ( ! GoLive::allows( $b ) ) {
			return array( 'ok' => false, 'error' => GoLive::WHY );
		}
		if ( null === self::route( $b ) ) {
			return array( 'ok' => false, 'error' => 'manca il portale o un indirizzo email' );
		}
		$r = Templates::render( $key, $b, $lang );
		if ( $r['missing'] ) {
			return array( 'ok' => false, 'error' => 'nel modello manca il valore di ' . implode( ', ', $r['missing'] ) );
		}
		$id = Messages::insert( array( 'booking_id' => (int) $b['id'], 'dedupe' => "now:{$key}:" . Util::uuid4(), 'via' => (string) self::route( $b ), 'template' => $key, 'body' => $r['body'], 'status' => 'draft', 'is_read' => 1 ) );
		return $id ? self::send( $id ) : array( 'ok' => false, 'error' => 'messaggio non salvato' );
	}

	/* ---------- Automatismi ---------- */

	private static function ts( string $date, string $time ): int {
		return ( new \DateTimeImmutable( $date . ' ' . $time, wp_timezone() ) )->getTimestamp();
	}

	/**
	 * Quando va mandato un modello per una prenotazione. Null = mai.
	 *
	 * @param array<string,mixed> $b
	 */
	public static function due_at( string $key, array $b ): ?int {
		$t      = Templates::defaults()[ $key ];
		if ( in_array( $t['anchor'], array( 'accepted', 'completed', 'manual' ), true ) ) {
			return null; // Parte quando succede qualcosa, non a orario.
		}
		$booked = ! empty( $b['booked_at'] ) ? Util::mysql_to_ts( (string) $b['booked_at'] ) : 0;
		if ( 'booked' === $t['anchor'] ) {
			return $booked > 0 ? $booked : null;
		}
		$day = Util::add_days( (string) $b[ $t['anchor'] ], (int) Settings::get( "messages.{$key}_days", $t['days'] ) );
		$due = self::ts( $day, (string) Settings::get( "messages.{$key}_time", $t['time'] ) );
		// Prenotazione arrivata dopo il momento previsto (ultimo minuto): il messaggio parte poco dopo la prenotazione.
		if ( str_starts_with( $key, 'documents' ) && $booked > $due ) {
			return null; // Il link è già nella conferma appena mandata.
		}
		if ( 'arrival' === $t['anchor'] && $booked > $due ) {
			$due = $booked + 10 * MINUTE_IN_SECONDS;
		}
		return $due;
	}

	/** Il link del check-in è già arrivato negli ultimi due giorni? @param array<string,mixed> $b */
	private static function just_told( array $b, int $now ): bool {
		$from = Util::ts_to_mysql( $now - 2 * DAY_IN_SECONDS );
		foreach ( Messages::for_booking( (int) $b['id'] ) as $m ) {
			if ( 'host' === $m['direction'] && 'sent' === $m['status'] && (string) $m['message_at'] > $from && str_contains( (string) $m['body'], 'cvm_checkin=' ) ) {
				return true;
			}
		}
		return false;
	}

	public static function quiet( int $now ): bool {
		$t    = wp_date( 'H:i', $now );
		$from = (string) Settings::get( 'messages.quiet_from', '21:00' );
		$to   = (string) Settings::get( 'messages.quiet_to', '08:00' );
		if ( $from === $to ) {
			return false;
		}
		return $from < $to ? ( $t >= $from && $t < $to ) : ( $t >= $from || $t < $to );
	}

	/**
	 * Prepara i messaggi maturi e invia quelli che hanno il via libera.
	 *
	 * @return array{drafted:int,sent:int,failed:int}
	 */
	public static function automate( ?int $now = null ): array {
		$out = array( 'drafted' => 0, 'sent' => 0, 'failed' => 0 );
		if ( ! GoLive::live() || ! Settings::get( 'messages.auto_enabled', false ) ) {
			return $out;
		}
		$now   = $now ?? time();
		$today = wp_date( 'Y-m-d', $now );
		$sent  = 0;
		$rows  = Bookings::dedupe( Bookings::in_range( Util::add_days( $today, -40 ), Util::add_days( $today, 730 ) ) );
		foreach ( $rows as $b ) {
			if ( 'confirmed' !== $b['status'] || null === self::route( $b ) ) {
				continue;
			}
			foreach ( array_keys( Templates::defaults() ) as $key ) {
				$mode = (string) Settings::get( "messages.{$key}_mode", 'suggest' );
				// Le prenotazioni dal sito hanno già la loro email di conferma.
				if ( 'off' === $mode || ( 'confirm' === $key && 'direct' === $b['source'] ) ) {
					continue;
				}
				$due = self::due_at( $key, $b );
				if ( null === $due || $due > $now || $now - $due > self::GRACE ) {
					continue;
				}
				if ( 'arrival' === Templates::defaults()[ $key ]['anchor'] && $now > self::ts( (string) $b['departure'], '10:00' ) ) {
					continue;
				}
				if ( str_starts_with( $key, 'documents' ) && \CVM\Checkin\Module::done( $b ) ) {
					continue; // Ha già fatto tutto.
				}
				if ( str_starts_with( $key, 'documents' ) && self::just_told( $b, $now ) ) {
					continue; // Il link è partito da poco: niente doppioni.
				}
				if ( Templates::uses( $key, $b, '{guide_link}' ) && \CVM\Guide\Module::waiting( $b ) ) {
					continue; // Documenti o tassa mancanti: se ne riparla al prossimo giro.
				}
				if ( Templates::uses( $key, $b, '{lockbox_code}' ) && ! \CVM\Guide\Service::code_visible( $b, $now ) ) {
					continue; // Il codice si dà solo a ridosso dell'arrivo.
				}
				$dedupe = "auto:{$key}:{$b['id']}";
				if ( Messages::find_by_dedupe( $dedupe ) ) {
					continue;
				}
				if ( 'auto' === $mode && ( self::quiet( $now ) || $sent >= self::MAX_PER_RUN ) ) {
					continue; // Se ne riparla al prossimo giro.
				}
				$r  = Templates::render( $key, $b );
				$id = Messages::insert(
					array(
						'booking_id' => (int) $b['id'],
						'dedupe'     => $dedupe,
						'via'        => (string) self::route( $b ),
						'template'   => $key,
						'body'       => $r['body'],
						'status'     => 'draft',
						'is_read'    => 1,
					)
				);
				if ( ! $id ) {
					continue;
				}
				if ( $r['missing'] ) {
					Messages::update( $id, array( 'error' => 'Da completare: ' . implode( ', ', $r['missing'] ) ) );
				}
				if ( 'auto' !== $mode || $r['missing'] ) {
					++$out['drafted'];
					continue;
				}
				++$sent;
				++$out[ self::send( $id )['ok'] ? 'sent' : 'failed' ];
			}
		}
		if ( array_sum( $out ) ) {
			Log::info( 'messages', 'Messaggi automatici', $out );
		}
		return $out;
	}
}
