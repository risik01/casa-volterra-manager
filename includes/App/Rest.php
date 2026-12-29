<?php
namespace CVM\App;

use CVM\Mail\Box;
use CVM\Mail\Mime;
use CVM\Admin\Admin;
use CVM\Admin\CheckinPage;
use CVM\Articles\Service as Articles;
use CVM\Audit\Module as Audit;
use CVM\Channels;
use CVM\Checkin\Documents;
use CVM\Checkin\Service as Checkin;
use CVM\Checkin\Store;
use CVM\GoLive;
use CVM\Guests\Reviews;
use CVM\Guide\Chat;
use CVM\Installer;
use CVM\Messages\Assistant;
use CVM\Messages\Service;
use CVM\Messages\Templates;
use CVM\Modules;
use CVM\Pricing\Claude;
use CVM\Pricing\Engine;
use CVM\Repo\Bookings;
use CVM\Repo\Messages;
use CVM\Repo\Payments;
use CVM\Stats\Report;
use CVM\Settings;
use CVM\Util;
use CVM\Vault;

defined( 'ABSPATH' ) || exit;

/** Dati per le schermate dell'app. Le azioni (inviare, accettare, bloccare…) sono quelle già usate dall'area admin. */
final class Rest {

	public static function register(): void {
		register_rest_route( 'cvm/v1', '/app/ack', array( 'methods' => 'POST', 'callback' => array( self::class, 'ack' ), 'permission_callback' => '__return_true' ) );
		foreach ( array( 'home' => 'GET', 'threads' => 'GET', 'thread/(?P<id>\d+)' => 'GET', 'mail/(?P<id>\d+)' => 'GET', 'chat/(?P<id>\d+)' => 'GET', 'guests' => 'GET', 'guest/(?P<id>\d+)' => 'GET', 'device' => 'POST', 'prefs' => 'POST', 'view' => 'POST', 'mode' => 'POST', 'note' => 'POST', 'notices' => 'GET', 'stats' => 'GET', 'cleantext' => 'GET', 'more' => 'GET', 'money' => 'GET', 'prices' => 'GET', 'articles' => 'GET', 'article/(?P<id>\d+)' => 'GET', 'reviews' => 'GET', 'site' => 'GET' ) as $path => $m ) {
			register_rest_route( 'cvm/v1', '/admin/app/' . $path, array( 'methods' => $m, 'callback' => array( self::class, (string) strtok( $path, '/' ) ), 'permission_callback' => static fn(): bool => current_user_can( Installer::CAP_MANAGE ) || ( 'device' === $path && current_user_can( Installer::CAP_CLEAN ) ) ) );
		}
	}

	/** Il telefono conferma di aver mostrato una notifica. Senza accesso: vale solo per un dispositivo collegato, e non dà nessun dato. */
	public static function ack( \WP_REST_Request $req ): \WP_REST_Response {
		$ok = is_string( $req->get_param( 'n' ) ) && is_string( $req->get_param( 'd' ) ) && Push::ack( $req->get_param( 'n' ), $req->get_param( 'd' ) );
		return new \WP_REST_Response( array( 'ok' => $ok ), $ok ? 200 : 404 );
	}

	/** @param array<string,mixed> $d */
	private static function ok( array $d ): \WP_REST_Response {
		$r = new \WP_REST_Response( $d + array( 'ok' => true ) );
		$r->header( 'Cache-Control', 'no-store, private' );
		return $r;
	}

	private static function error( string $m, int $s = 400 ): \WP_Error {
		return new \WP_Error( 'cvm_error', $m, array( 'status' => $s ) );
	}

	/** Prenotazioni confermate da ieri in poi, più vicine per prime. @return array<int,array<string,mixed>> */
	private static function upcoming( int $days ): array {
		$t = Util::today();
		return array_values( array_filter( Bookings::dedupe( Bookings::in_range( Util::add_days( $t, -1 ), Util::add_days( $t, $days ) ) ), static fn( $b ) => 'confirmed' === $b['status'] && $b['departure'] >= $t ) );
	}

	/** Chi aspetta che tu accetti i documenti. @return array<int,array<string,mixed>> */
	public static function to_review(): array {
		if ( ! Modules::enabled( 'checkin' ) || ! Settings::get( 'checkin.require_id', true ) ) {
			return array();
		}
		$out = array();
		foreach ( Store::where( "status = 'submitted' AND identified_at IS NULL ORDER BY submitted_at DESC LIMIT 40" ) as $r ) {
			$b = Bookings::find( (int) $r['booking_id'] );
			if ( $b && 'confirmed' === $b['status'] && $b['departure'] >= Util::today() && Checkin::state( $b )['review'] ) {
				$out[] = $b;
			}
		}
		return $out;
	}

	/** @param array<string,mixed> $b @return array<string,mixed> */
	private static function card( array $b ): array {
		$t = Util::today();
		$d = Util::nights( $t, (string) $b['arrival'] );
		$n = (int) $b['adults'] + (int) $b['children'];
		$c = array(
			'id'      => (int) $b['id'],
			'name'    => Module::name( $b ),
			'channel' => Channels::label( (string) $b['channel'] ),
			'color'   => (string) Settings::get( "channels.{$b['channel']}.color", '#7A6F8F' ),
			'dates'   => Module::dates( $b ),
			'nights'  => (int) $b['nights'],
			'people'  => $n,
			'when'    => $b['arrival'] > $t ? ( 1 === $d ? 'Arriva domani' : "Arriva tra {$d} giorni" ) : ( $b['arrival'] === $t ? 'Arriva oggi' : ( $b['departure'] > $t ? 'In casa' : ( $b['departure'] === $t ? 'Parte oggi' : 'Partito' ) ) ),
			'step'    => '',
			'step_label' => '',
		) + Report::tag( $b );
		if ( Modules::enabled( 'checkin' ) && 'confirmed' === $b['status'] ) {
			$c['step']       = CheckinPage::step( $b, Checkin::state( $b ) );
			$c['step_label'] = CheckinPage::STEPS[ $c['step'] ];
			if ( 'todo' === $c['step'] && ! GoLive::allows( $b ) ) {
				$c['step'] = $c['step_label'] = ''; // Prima della messa in servizio il check-in si fa altrove: "non ha iniziato" sarebbe falso.
			}
		}
		return $c;
	}

	/** La scheda breve con il passo che manca. @param array<string,mixed> $b @return array<string,mixed> */
	private static function full( array $b ): array {
		$c = self::card( $b );
		$l = '' === $c['step'] ? array() : Todo::of( $b );
		return $c + array( 'steps' => count( $l ), 'done' => count( array_filter( $l, static fn( $x ) => $x['done'] ) ) );
	}

	public static function home(): \WP_REST_Response {
		$t    = Util::today();
		$rows = self::upcoming( 120 );
		$c    = Modules::enabled( 'messages' ) ? Messages::counts() : array( 'unread' => 0, 'draft' => 0, 'failed' => 0 );
		$todo = array();
		foreach ( self::to_review() as $b ) {
			$todo[] = array( 'text' => 'Accetta i documenti di ' . Module::name( $b ), 'sub' => Module::dates( $b ), 'to' => '#/ospiti/' . (int) $b['id'] );
		}
		if ( $c['draft'] ) {
			$todo[] = array( 'text' => 1 === $c['draft'] ? 'Una risposta da approvare' : $c['draft'] . ' risposte da approvare', 'sub' => '', 'to' => '#/messaggi' );
		}
		if ( $c['unread'] ) {
			$todo[] = array( 'text' => 1 === $c['unread'] ? 'Un messaggio da leggere' : $c['unread'] . ' messaggi da leggere', 'sub' => '', 'to' => '#/messaggi' );
		}
		if ( $c['failed'] ) {
			$todo[] = array( 'text' => 1 === $c['failed'] ? 'Un messaggio non è partito' : $c['failed'] . ' messaggi non sono partiti', 'sub' => 'Controllali sul sito', 'link' => admin_url( 'admin.php?page=cvm-messages&tab=coda' ) );
		}
		foreach ( Admin::health() as $h ) {
			if ( in_array( $h['type'], array( 'error', 'warning' ), true ) && ! preg_match( '/^(Messaggi|Check-in: \d+ ospiti)/', $h['text'] ) ) {
				$todo[] = array( 'text' => $h['text'], 'sub' => '', 'link' => $h['link'] ?? admin_url( 'admin.php?page=cvm-dashboard' ) );
			}
		}
		$next = array_values( array_filter( $rows, static fn( $b ) => $b['arrival'] > $t ) );
		$m    = substr( $t, 0, 7 );
		$mon  = Report::sum( Report::pick( Report::data()['stays'], $m ) );
		$wait = Modules::enabled( 'pricing' ) ? count( Engine::waiting( self::proposals() ) ) : 0;
		$seen = (int) get_user_meta( get_current_user_id(), 'cvm_notices_seen', true );
		return self::ok(
			array(
				'show'    => (array) Settings::get( 'app.home', array_keys( Module::HOME ) ),
				'month'   => array( 'label' => ucfirst( wp_date( 'F' ) ), 'gross' => Util::money( $mon['gross'] ), 'net' => Util::money( $mon['net'] ), 'n' => $mon['n'], 'nights' => (int) $mon['nights'], 'pct' => (int) round( 100 * ( Report::slept()[ $m ] ?? 0 ) / (int) gmdate( 't' ) ) ),
				'prices'  => array( 'wait' => $wait, 'mode' => Engine::mode() ),
				'notices' => count( array_filter( Push::log(), static fn( $x ) => $x['at'] > $seen ) ),
				'quiet'   => 'quiet' === Push::health( Push::devices()[ Push::mine() ] ?? array() ),
				'date'  => ucfirst( wp_date( 'l j F' ) ),
				'live'  => GoLive::live(),
				'today' => array_map( array( self::class, 'full' ), array_values( array_filter( $rows, static fn( $b ) => $b['arrival'] <= $t ) ) ),
				'next'  => array_map( array( self::class, 'full' ), array_slice( $next, 0, 4 ) ),
				'todo'  => $todo,
				'clean' => Modules::enabled( 'cleaning' ) ? array_map( static fn( $j ) => \CVM\Cleaning\Service::view( $j, true ), array_slice( array_values( array_filter( \CVM\Cleaning\Service::jobs( $t, Util::add_days( $t, 60 ) ), static fn( $j ) => 'skipped' !== $j['row']['status'] ) ), 0, 2 ) ) : array(),
				'count' => Module::count(),
				'push'  => '' !== Push::mine(),
			)
		);
	}

	public static function threads(): \WP_REST_Response {
		if ( ! Modules::enabled( 'messages' ) ) {
			return self::ok( array( 'threads' => array(), 'off' => true ) );
		}
		\CVM\Live::nudge();
		$draft = array();
		foreach ( Messages::by_status( array( 'draft' ) ) as $m ) {
			$draft[ (int) $m['booking_id'] ] = true;
		}
		$seen = array();
		$out  = array();
		$add  = static function ( array $b, string $last, string $at, int $unread, string $sort = '9' ) use ( &$out, &$seen, $draft ): void {
			$seen[ (int) $b['id'] ] = true;
			$out[]                  = array( 'id' => (int) $b['id'], 'name' => Module::name( $b ), 'channel' => Channels::label( (string) $b['channel'] ), 'color' => (string) Settings::get( "channels.{$b['channel']}.color", '#7A6F8F' ), 'dates' => Module::dates( $b ), 'last' => wp_html_excerpt( $last, 110, '…' ), 'at' => $at, 'unread' => $unread, 'draft' => isset( $draft[ (int) $b['id'] ] ), 'sort' => $sort );
		};
		foreach ( Messages::threads() as $t ) {
			$add( $t, (string) $t['last_body'], Admin::format_dt( (string) $t['last_at'] ), (int) $t['unread'], (string) $t['last_at'] );
		}
		// Un messaggio programmato può aspettare l'approvazione anche se con l'ospite non si è ancora parlato.
		foreach ( array_keys( array_diff_key( $draft, $seen ) ) as $id ) {
			$b = Bookings::find( $id );
			if ( $b ) {
				$add( $b, 'Messaggio da approvare', '', 0 );
			}
		}
		$boxes = Box::boxes();
		foreach ( $boxes ? Box::threads() : array() as $t ) {
			$out[] = array( 'id' => 'm' . (int) $t['id'], 'name' => '' !== (string) $t['who'] ? (string) $t['who'] : (string) $t['other'], 'channel' => 'Email', 'color' => '#3c6e71', 'dates' => (string) ( $boxes[ $t['box'] ]['user'] ?? 'Email' ), 'last' => wp_html_excerpt( $t['subject'] . ' · ' . $t['body'], 110, '…' ), 'at' => Admin::format_dt( (string) $t['message_at'] ), 'unread' => (int) $t['unread'], 'draft' => false, 'sort' => (string) $t['message_at'] );
		}
		usort( $out, static fn( $a, $z ) => strcmp( $z['sort'], $a['sort'] ) );
		$chats = array();
		foreach ( Modules::enabled( 'guide' ) ? Chat::threads( 20 ) : array() as $c ) {
			$chats[] = array( 'id' => (int) $c['id'], 'name' => Module::name( $c ), 'color' => (string) Settings::get( "channels.{$c['channel']}.color", '#7A6F8F' ), 'dates' => Module::dates( $c ), 'last' => wp_html_excerpt( (string) $c['last_body'], 110, '…' ), 'at' => Admin::format_dt( (string) $c['last_at'] ) );
		}
		return self::ok( array( 'threads' => $out, 'chats' => $chats ) );
	}

	/** @return \WP_REST_Response|\WP_Error */
	public static function thread( \WP_REST_Request $req ) {
		$b = Bookings::find( (int) $req['id'] );
		if ( ! $b || ! Modules::enabled( 'messages' ) ) {
			return self::error( 'Conversazione non trovata.', 404 );
		}
		$id     = (int) $b['id'];
		$flow   = array();
		$drafts = array();
		$tpl    = Templates::defaults();
		foreach ( Messages::for_booking( $id ) as $m ) {
			$label = $tpl[ $m['template'] ]['label'] ?? ( Assistant::TEMPLATE === $m['template'] ? 'Bozza dell\'assistente' : '' );
			if ( 'skipped' === $m['status'] ) {
				continue;
			}
			if ( 'draft' === $m['status'] ) {
				if ( Assistant::TEMPLATE !== $m['template'] || ! Assistant::stale( $m ) ) {
					$drafts[] = array( 'id' => (int) $m['id'], 'label' => $label ?: 'Da approvare', 'body' => (string) $m['body'], 'note' => (string) $m['error'] );
				}
				continue;
			}
			$flow[] = array( 'from' => (string) $m['direction'], 'body' => (string) $m['body'], 'at' => Admin::format_dt( (string) $m['message_at'] ), 'label' => 'guest' === $m['direction'] ? '' : ( Assistant::TEMPLATE === $m['template'] ? '' : $label ), 'bad' => in_array( $m['status'], array( 'failed', 'unknown', 'sending' ), true ) ? Messages::STATUS_LABELS[ $m['status'] ] : '' );
		}
		Service::mark_read( $id );
		$route = Service::route( $b );
		return self::ok( array( 'booking' => self::card( $b ), 'flow' => $flow, 'drafts' => $drafts, 'route' => 'email' === $route ? 'email' : ( $route ? Channels::label( (string) $b['channel'] ) : '' ), 'why' => Service::why_not( $b ), 'ai' => Claude::configured(), 'templates' => array_map( static fn( $t ) => $t['label'], $tpl ), 'count' => Module::count() ) );
	}

	/** Conversazione per email. @return \WP_REST_Response|\WP_Error */
	public static function mail( \WP_REST_Request $req ) {
		$m = Box::find( (int) $req['id'] );
		if ( ! $m || ! Modules::enabled( 'messages' ) ) {
			return self::error( 'Conversazione non trovata.', 404 );
		}
		$flow = array();
		$name = (string) $m['other'];
		foreach ( Box::flow( $m ) as $x ) {
			$name   = '' !== (string) $x['name'] ? (string) $x['name'] : $name;
			$files  = (array) json_decode( (string) $x['files'], true );
			$flow[] = array( 'from' => 'in' === $x['direction'] ? 'guest' : 'host', 'body' => $x['subject'] . "\n\n" . Mime::fresh( (string) $x['body'] ) . ( $files ? "\n\n📎 " . implode( ', ', $files ) : '' ), 'at' => Admin::format_dt( (string) $x['message_at'] ), 'label' => '', 'bad' => '' );
		}
		Box::mark_read( $m );
		$box = Box::boxes()[ $m['box'] ] ?? null;
		return self::ok( array( 'name' => $name, 'other' => (string) $m['other'], 'box' => $box ? $box['user'] : '', 'booking' => (int) $m['booking_id'], 'flow' => $flow, 'count' => Module::count() ) );
	}

	/** Conversazione con la chat della guida, in sola lettura. @return \WP_REST_Response|\WP_Error */
	public static function chat( \WP_REST_Request $req ) {
		$b = Bookings::find( (int) $req['id'] );
		if ( ! $b ) {
			return self::error( 'Conversazione non trovata.', 404 );
		}
		$flow = array();
		foreach ( Chat::history( (int) $b['id'] ) as $m ) {
			$flow[] = array( 'from' => 'guest' === $m['role'] ? 'guest' : 'host', 'body' => (string) $m['body'], 'at' => Admin::format_dt( (string) $m['created_at'] ), 'label' => '' !== $m['flag'] ? 'passata a te' : '', 'bad' => '' );
		}
		return self::ok( array( 'booking' => self::card( $b ), 'flow' => $flow, 'write' => Modules::enabled( 'messages' ) && null !== Service::route( $b ), 'phone' => (string) $b['phone'] ) );
	}

	public static function guests( ?\WP_REST_Request $req = null ): \WP_REST_Response {
		if ( $req && $req->get_param( 'past' ) ) {
			$t    = Util::today();
			$rows = array_reverse( array_values( array_filter( Bookings::dedupe( Bookings::in_range( Util::add_days( $t, -180 ), $t ) ), static fn( $b ) => 'confirmed' === $b['status'] && $b['departure'] < $t ) ) );
			return self::ok( array( 'guests' => array_map( static fn( $b ) => array( 'step' => '', 'step_label' => '' ) + self::card( $b ), $rows ), 'past' => true ) );
		}
		$rows = self::upcoming( 540 );
		$test = Modules::enabled( 'checkin' ) ? Checkin::test_booking() : null;
		if ( $test && 'submitted' === Store::get( (int) $test['id'] )['status'] && ! in_array( (int) $test['id'], array_map( static fn( $b ) => (int) $b['id'], $rows ), true ) ) {
			$rows[] = $test;
		}
		return self::ok( array( 'guests' => array_map( array( self::class, 'card' ), $rows ), 'live' => GoLive::live() ) );
	}

	/** @return \WP_REST_Response|\WP_Error */
	public static function guest( \WP_REST_Request $req ) {
		$b = Bookings::find( (int) $req['id'] );
		if ( ! $b || 'block' === $b['status'] ) {
			return self::error( 'Prenotazione non trovata.', 404 );
		}
		$id  = (int) $b['id'];
		$st  = Report::of( $id );
		$pay = array();
		foreach ( 'direct' === $b['source'] ? Payments::for_booking( $id ) : array() as $p ) {
			$pay[] = array( 'label' => Payments::KIND_LABELS[ $p['kind'] ] ?? (string) $p['kind'], 'amount' => Util::money( (float) $p['amount'] ), 'status' => Payments::STATUS_LABELS[ $p['status'] ] ?? (string) $p['status'] );
		}
		$job  = Modules::enabled( 'cleaning' ) ? \CVM\Cleaning\Service::find( 'd:' . $b['departure'] ) : null;
		$last = null;
		foreach ( Modules::enabled( 'messages' ) ? Messages::for_booking( $id ) : array() as $m ) {
			$last = in_array( $m['status'], array( 'sent', 'received' ), true ) ? $m : $last;
		}
		$out = array(
			'show'    => (array) Settings::get( 'app.guest', array_keys( Module::GUEST ) ),
			'steps'   => Todo::of( $b ),
			'money'   => $st ? array( 'gross' => $st['gross'] > 0 ? Util::money( $st['gross'] ) : '', 'commission' => 'manca' === $st['how'] ? 'Non si sa' : Util::money( $st['commission'] ) . ( 'stima' === $st['how'] ? ' (stimata)' : '' ), 'net' => $st['gross'] > 0 ? Util::money( $st['net'] ) : '', 'cleaning' => $st['cleaning'] ? Util::money( $st['cleaning'] ) : '', 'night' => $st['gross'] > 0 && $st['nights'] ? Util::money( $st['gross'] / $st['nights'] ) : '', 'payments' => $pay ) : null,
			'who'     => $st ? array( 'before' => array_map( static fn( $d ) => Util::format_date_it( $d, false ), Report::before( $st ) ), 'booking' => 'booking' === $st['channel'], 'genius' => $st['genius'], 'pct' => $st['pct'], 'profile' => $st['profile'], 'until' => $st['profile'] ? Util::format_date_it( $st['profile_until'], false ) : '' ) : null,
			'ref'     => (string) $b['channel_ref'],
			'booked'  => $b['booked_at'] ? Admin::format_dt( (string) $b['booked_at'] ) : '',
			'lang'    => '' !== (string) $b['lang'] && class_exists( 'Locale' ) ? ucfirst( (string) \Locale::getDisplayLanguage( (string) $b['lang'], 'it' ) ) : strtoupper( (string) $b['lang'] ),
			'split'   => \CVM\Cleaning\Service::people( $b ),
			'times'   => array( Util::format_date_it( (string) $b['arrival'] ) . ', dalle ' . Settings::get( 'property.checkin_time', '15:00' ), Util::format_date_it( (string) $b['departure'] ) . ', entro le ' . Settings::get( 'property.checkout_time', '11:00' ) ),
			'clean'   => $job ? \CVM\Cleaning\Service::view( $job, true ) : null,
			'last'    => $last ? array( 'from' => (string) $last['direction'], 'body' => wp_html_excerpt( (string) $last['body'], 120, '…' ), 'at' => Admin::format_dt( (string) $last['message_at'] ) ) : null,
			'guide'   => Modules::enabled( 'guide' ) && 'confirmed' === $b['status'] ? \CVM\Guide\Service::url( $b ) : '',
			'booking' => self::card( $b ) + array( 'phone' => (string) $b['phone'], 'email' => (string) $b['email'], 'total' => (float) $b['total'] > 0 ? Util::money( (float) $b['total'] ) : '', 'status' => (string) $b['status'], 'notes' => (string) ( $b['guest_notes'] ?? '' ), 'mine' => (string) ( $b['internal_notes'] ?? '' ), 'arrival_time' => (string) $b['arrival_time'] ),
			'write'   => Modules::enabled( 'messages' ) && null !== Service::route( $b ),
			'chat'    => Modules::enabled( 'guide' ) ? Chat::count( $id ) : 0,
			'web'     => admin_url( 'admin.php?page=cvm-bookings&booking=' . $id ),
			'live'    => GoLive::allows( $b ),
			'checkin' => null,
		);
		if ( ! Modules::enabled( 'checkin' ) || 'confirmed' !== $b['status'] ) {
			return self::ok( $out );
		}
		$s    = Checkin::state( $b );
		$open = Vault::open();
		$i    = Documents::info( $s['row'] );
		$c    = array(
			'submitted'  => $s['submitted'],
			'docs'       => $s['docs'],
			'review'     => $s['review'],
			'identified' => $s['identified'],
			'ready'      => $s['ready'],
			'needs_me'   => (bool) Settings::get( 'checkin.require_id', true ),
			'left'       => $s['left'] >= 0.01 ? Util::money( $s['left'] ) : '',
			'paid'       => $s['paid'] > 0 ? Util::money( $s['paid'] ) : '',
			'info_at'    => $s['row']['info_at'] ? Admin::format_dt( (string) $s['row']['info_at'] ) : '',
			'open'       => $open,
			'offices'    => Modules::enabled( 'compliance' ) ? Todo::offices( $b, $s ) : array(),
			'vault'      => Vault::configured(),
			'link'       => Checkin::url( $b ),
			'web'        => admin_url( 'admin.php?page=cvm-checkin&booking=' . $id ),
			'flags'      => array_values( array_intersect_key( array( 'grey' => 'Le foto sono quasi senza colore: potrebbe essere una fotocopia.', 'name' => 'Il nome letto da Stripe è diverso da quello scritto dall\'ospite.' ), array_flip( $i['flags'] ) ) ),
			'has_photos' => (bool) Documents::stored( $id ),
			'photos'     => array(),
			'people'     => array(),
		);
		if ( $open ) {
			foreach ( Documents::stored( $id ) as $side ) {
				$c['photos'][] = array( 'label' => 'back' === $side ? 'Retro' : 'Fronte', 'src' => html_entity_decode( wp_nonce_url( add_query_arg( array( 'action' => 'cvm_doc', 'booking' => $id, 'side' => $side ), admin_url( 'admin-post.php' ) ), 'cvm_doc' ) ) );
			}
			foreach ( Store::guests( $s['row'] ) as $g ) {
				$c['people'][] = array( 'name' => $g['last'] . ' ' . $g['first'], 'birth' => Util::format_date_it( (string) $g['birth'], false ), 'citizen' => (string) $g['citizenship'], 'doc' => isset( $g['doc'] ) ? ( CheckinPage::DOCS[ $g['doc'] ] ?? '' ) . ' ' . $g['num'] : '', 'exempt' => '' !== (string) $g['exempt'] ? \CVM\Checkin\Tax::label( (string) $g['exempt'] ) : '' );
			}
		}
		$out['checkin'] = $c;
		return self::ok( $out );
	}

	/* ---------- Altro ---------- */

	/** Proposte di prezzo da approvare. @return array<string,array<string,mixed>> */
	private static function proposals(): array {
		$t = Util::today();
		return Modules::enabled( 'pricing' ) ? Engine::changes( Engine::stored( $t, Util::add_days( $t, max( 30, (int) Settings::get( 'pricing.horizon_days', 365 ) ) ) ) ) : array();
	}

	private static function editor(): bool {
		return current_user_can( 'publish_posts' );
	}

	public static function more(): \WP_REST_Response {
		$t = Util::today();
		$m = Bookings::occupancy( substr( $t, 0, 7 ) . '-01', gmdate( 'Y-m-01', (int) strtotime( substr( $t, 0, 7 ) . '-01 +1 month UTC' ) ) );
		return self::ok(
			array(
				'month'    => ucfirst( wp_date( 'F' ) ) . ': ' . Util::money( $m['revenue'] ),
				'prices'   => Modules::enabled( 'pricing' ) ? count( Engine::waiting( self::proposals() ) ) : null,
				'soon'     => Modules::enabled( 'pricing' ) ? count( self::proposals() ) - count( Engine::waiting( self::proposals() ) ) : 0,
				'pmode'    => Modules::enabled( 'pricing' ) ? Engine::mode() : 'off',
				'articles' => self::editor() ? count( Articles::drafts() ) : null,
				'reviews'  => Modules::enabled( 'guests' ) ? count( Reviews::all() ) : null,
				'site'     => current_user_can( 'manage_options' ) ? count( Audit::bad() ) : null,
				'cleaning' => Modules::enabled( 'cleaning' ),
			)
		);
	}

	/** Le statistiche del plugin, in piccolo. */
	public static function stats( \WP_REST_Request $req ): \WP_REST_Response {
		$years = Report::years();
		$now   = substr( Util::today(), 0, 4 );
		$y     = (string) $req->get_param( 'year' );
		$y     = 'tutto' === $y ? '' : ( in_array( (int) $y, $years, true ) ? $y : $now );
		$d     = Report::data();
		$rows  = Report::pick( $d['stays'], $y );
		$s     = Report::sum( $rows, Report::pick( $d['orphans'], $y ), count( Report::pick( $d['cancelled'], $y ) ) );
		$next  = Report::sum( array_filter( $rows, static fn( $r ) => $r['arrival'] > Util::today() ) );
		$prev  = '' !== $y ? Report::sum( Report::pick( $d['stays'], (string) ( (int) $y - 1 ) ) ) : null;
		$by    = array();
		foreach ( Report::CHANNELS as $c => $color ) {
			$x = Report::sum( Report::pick( $rows, '', $c ) );
			if ( $x['n'] ) {
				$by[] = array( 'label' => Channels::label( $c ), 'color' => $color, 'n' => $x['n'], 'nights' => (int) $x['nights'], 'gross' => $x['gross'], 'net' => $x['net'], 'gross_label' => Util::money( $x['gross'] ), 'net_label' => Util::money( $x['net'] ), 'adr' => Util::money( $x['adr'] ) );
			}
		}
		$cols  = array();
		$slept = Report::slept();
		if ( '' !== $y ) {
			// Dal mese più recente al più vecchio, con l'anno accanto. I mesi futuri ancora vuoti non si elencano.
			$this_month = substr( Util::today(), 0, 7 );
			for ( $i = 12; $i >= 1; $i-- ) {
				$m = sprintf( '%s-%02d', $y, $i );
				$x = Report::sum( Report::pick( $rows, $m ) );
				if ( $m > $this_month && ! $x['n'] && empty( $slept[ $m ] ) ) {
					continue;
				}
				$cols[] = array( 'label' => ucfirst( wp_date( 'F Y', (int) strtotime( $m . '-15 12:00 UTC' ) ) ), 'gross' => $x['gross'], 'text' => Util::money( $x['gross'] ), 'n' => $x['n'], 'pct' => (int) round( 100 * ( $slept[ $m ] ?? 0 ) / (int) gmdate( 't', (int) strtotime( $m . '-01 UTC' ) ) ), 'now' => $m === $this_month );
			}
		} else {
			foreach ( $years as $o ) {
				$x      = Report::sum( Report::pick( $rows, (string) $o ) );
				$cols[] = array( 'label' => (string) $o, 'gross' => $x['gross'], 'text' => Util::money( $x['gross'] ), 'n' => $x['n'], 'pct' => null, 'now' => (string) $o === $now );
			}
		}
		$split = static function ( string $k ) use ( $rows ): ?array {
			$known = array_filter( $rows, static fn( $r ) => null !== $r[ $k ] );
			return $known ? array( 'yes' => count( array_filter( $known, static fn( $r ) => $r[ $k ] ) ), 'all' => count( $known ) ) : null;
		};
		$up = static fn( float $a, float $b ): ?int => $b > 0 ? (int) round( ( $a - $b ) / $b * 100 ) : null;
		return self::ok( array(
			'year' => $y ?: 'tutto', 'years' => $years, 'n' => $s['n'], 'cancelled' => $s['cancelled'], 'nights' => (int) $s['nights'], 'stay' => number_format_i18n( $s['stay'], 1 ), 'guests' => (int) $s['guests'],
			'gross' => Util::money( $s['gross'] ), 'commission' => Util::money( $s['commission'] ), 'net' => Util::money( $s['net'] - $s['cost'] ), 'cost' => $s['cost'] > 0 ? Util::money( $s['cost'] ) : '', 'adr' => Util::money( $s['adr'] ), 'tax' => Util::money( $s['tax'] ), 'cleaning' => Util::money( $s['cleaning'] ),
			'next' => $next['n'] ? array( 'n' => $next['n'], 'gross' => Util::money( $next['gross'] ) ) : null, 'up' => $prev ? $up( $s['gross'], $prev['gross'] ) : null, 'before' => '' !== $y ? (string) ( (int) $y - 1 ) : '',
			'by' => $by, 'cols' => $cols, 'genius' => $split( 'genius' ), 'refund' => $split( 'refund' ), 'back' => count( Report::returning() ), 'web' => admin_url( 'admin.php?page=cvm-stats&anno=' . ( $y ?: 'tutto' ) ),
		) );
	}

	/** Le notifiche già mandate. Aprendo l'elenco diventano lette. */
	public static function notices(): \WP_REST_Response {
		$u    = get_current_user_id();
		$seen = (int) get_user_meta( $u, 'cvm_notices_seen', true );
		$me   = Push::mine();
		update_user_meta( $u, 'cvm_notices_seen', time() );
		return self::ok( array( 'mine' => $me, 'health' => Push::health( Push::devices()[ $me ] ?? array() ), 'list' => array_map( static fn( $x ) => array( 'title' => $x['title'], 'body' => $x['body'], 'to' => $x['to'], 'urgent' => $x['urgent'], 'at' => Admin::format_dt( Util::ts_to_mysql( (int) $x['at'] ) ), 'new' => $x['at'] > $seen, 'got' => ! empty( $x['got'] ), 'sent' => (int) $x['sent'], 'error' => $x['error'] ), Push::log() ) ) );
	}

	/** Il testo per chi pulisce. @return \WP_REST_Response|\WP_Error */
	public static function cleantext( \WP_REST_Request $req ) {
		$m = array_slice( array_values( array_unique( array_filter( explode( ',', (string) $req->get_param( 'months' ) ), static fn( $x ) => 1 === preg_match( '/^20\d\d-(0[1-9]|1[0-2])$/', $x ) ) ) ), 0, 13 );
		if ( ! Modules::enabled( 'cleaning' ) || ! $m ) {
			return self::error( 'Scegli almeno un mese.' );
		}
		return self::ok( array( 'text' => \CVM\Cleaning\Service::message( $m, (bool) $req->get_param( 'names' ) ) ) );
	}

	/** Note interne scritte dal telefono. @return \WP_REST_Response|\WP_Error */
	public static function note( \WP_REST_Request $req ) {
		$id = (int) $req->get_param( 'id' );
		if ( ! Bookings::find( $id ) || ! is_string( $req->get_param( 'text' ) ) ) {
			return self::error( 'Prenotazione non trovata.', 404 );
		}
		Bookings::set_internal_notes( $id, sanitize_textarea_field( $req->get_param( 'text' ) ) );
		return self::ok( array( 'message' => 'Nota salvata.' ) );
	}

	/** Prezzi: da soli o dopo il tuo sì. @return \WP_REST_Response|\WP_Error */
	public static function mode( \WP_REST_Request $req ) {
		$m = (string) $req->get_param( 'mode' );
		if ( ! in_array( $m, array( 'off', 'suggest', 'auto' ), true ) ) {
			return self::error( 'Scelta non valida.' );
		}
		Settings::update( array( 'pricing' => array( 'mode' => $m, 'auto_ask_pct' => max( 0, min( 100, (float) $req->get_param( 'ask' ) ) ) ) ) );
		\CVM\Log::info( 'pricing', 'Modalità dei prezzi cambiata dall\'app', array( 'mode' => $m, 'ask' => Settings::get( 'pricing.auto_ask_pct' ) ) );
		return self::ok( array( 'message' => array( 'off' => 'Prezzi dinamici spenti.', 'suggest' => 'D\'ora in poi ti chiedo prima.', 'auto' => 'D\'ora in poi li cambio da solo.' )[ $m ] ) );
	}

	/** Che cosa vedere nell'app. */
	public static function view( \WP_REST_Request $req ): \WP_REST_Response {
		$new = array();
		foreach ( array( 'tabs' => Module::TABS, 'home' => Module::HOME, 'guest' => Module::GUEST ) as $k => $all ) {
			if ( is_array( $req->get_param( $k ) ) ) {
				$new[ $k ] = array_values( array_intersect( $req->get_param( $k ), array_keys( $all ) ) );
			}
		}
		if ( isset( $new['tabs'] ) ) {
			$new['tabs'] = array_slice( $new['tabs'], 0, 3 );
		}
		if ( $new ) {
			Settings::update( array( 'app' => $new ) );
		}
		$l = static fn( array $all, array $on ): array => array_map( static fn( $k, $t ) => array( 'id' => $k, 'label' => $t, 'on' => in_array( $k, $on, true ) ), array_keys( $all ), $all );
		return self::ok( array( 'order' => Module::tabs(), 'tabs' => $l( Module::TABS, Module::tabs() ), 'home' => $l( Module::HOME, (array) Settings::get( 'app.home' ) ), 'guest' => $l( Module::GUEST, (array) Settings::get( 'app.guest' ) ) ) );
	}

	/** Notti e incassi mese per mese. */
	public static function money( \WP_REST_Request $req ): \WP_REST_Response {
		$now  = (int) substr( Util::today(), 0, 4 );
		$year = min( $now + 1, max( 2015, (int) ( $req->get_param( 'year' ) ?: $now ) ) );
		$rows = array();
		$sum  = array( 'nights' => 0, 'available' => 0, 'revenue' => 0.0 );
		for ( $i = 1; $i <= 12; $i++ ) {
			$a = sprintf( '%04d-%02d-01', $year, $i );
			$o = Bookings::occupancy( $a, 12 === $i ? ( $year + 1 ) . '-01-01' : sprintf( '%04d-%02d-01', $year, $i + 1 ) );
			foreach ( $sum as $k => $v ) {
				$sum[ $k ] = $v + $o[ $k ];
			}
			$rows[] = array( 'month' => ucfirst( wp_date( 'F', (int) strtotime( $a . ' 12:00 UTC' ) ) ), 'nights' => $o['nights'], 'pct' => (int) round( 100 * $o['occupancy'] ), 'raw' => $o['revenue'], 'revenue' => Util::money( $o['revenue'] ), 'now' => substr( Util::today(), 0, 7 ) === substr( $a, 0, 7 ) );
		}
		return self::ok( array( 'year' => $year, 'last' => $now + 1, 'rows' => $rows, 'total' => Util::money( $sum['revenue'] ), 'nights' => $sum['nights'], 'pct' => (int) round( 100 * $sum['nights'] / max( 1, $sum['available'] ) ) ) );
	}

	public static function prices(): \WP_REST_Response {
		$out = array();
		$all = self::proposals();
		foreach ( Engine::waiting( $all ) as $d => $r ) {
			$ts    = (int) strtotime( $d . ' 12:00 UTC' );
			$out[] = array( 'day' => $d, 'month' => ucfirst( wp_date( 'F Y', $ts ) ), 'label' => ucfirst( wp_date( 'D j', $ts ) ), 'now' => null === $r['current'] ? '' : Util::money( (float) $r['current'] ), 'price' => Util::money( (float) $r['price'] ), 'up' => null !== $r['current'] ? (float) $r['price'] <=> (float) $r['current'] : 0, 'min' => (int) $r['min_stay'], 'min_now' => (int) ( $r['current_min_stay'] ?? 0 ) );
		}
		return self::ok( array( 'days' => $out, 'soon' => count( $all ) - count( $out ), 'mode' => Engine::mode(), 'ask' => (float) Settings::get( 'pricing.auto_ask_pct', 0 ), 'min' => Util::money( (float) Settings::get( 'pricing.absolute_min', 60 ) ), 'step' => (int) Settings::get( 'pricing.max_change_pct', 20 ) ) );
	}

	public static function articles(): \WP_REST_Response {
		return self::ok( array( 'drafts' => array_map( static fn( $p ) => array( 'id' => $p->ID, 'title' => wp_strip_all_tags( $p->post_title ), 'at' => wp_date( 'j M', (int) strtotime( $p->post_modified_gmt . ' UTC' ) ), 'words' => count( preg_split( '/\s+/u', trim( wp_strip_all_tags( $p->post_content ) ) ) ?: array() ) ), self::editor() ? Articles::drafts() : array() ) ) );
	}

	/** Testo dell'articolo a blocchi, senza HTML. @return \WP_REST_Response|\WP_Error */
	public static function article( \WP_REST_Request $req ) {
		$p = get_post( (int) $req['id'] );
		if ( ! self::editor() || ! $p || 'draft' !== $p->post_status || ! get_post_meta( $p->ID, Articles::META, true ) ) {
			return self::error( 'Bozza non trovata.', 404 );
		}
		$out = array();
		preg_match_all( '#<(h[2-4]|p|li|figcaption)\b[^>]*>(.*?)</\1>#is', $p->post_content, $m, PREG_SET_ORDER );
		foreach ( $m as $x ) {
			$s = trim( html_entity_decode( wp_strip_all_tags( $x[2] ), ENT_QUOTES, 'UTF-8' ) );
			if ( '' !== $s ) {
				$out[] = array( strtolower( $x[1] ), $s );
			}
		}
		return self::ok( array( 'id' => $p->ID, 'title' => wp_strip_all_tags( $p->post_title ), 'image' => (string) get_the_post_thumbnail_url( $p, 'medium_large' ), 'body' => $out, 'edit' => admin_url( 'post.php?post=' . $p->ID . '&action=edit' ) ) );
	}

	public static function reviews(): \WP_REST_Response {
		$out = array();
		foreach ( Modules::enabled( 'guests' ) ? array_slice( Reviews::all(), 0, 60 ) : array() as $r ) {
			$out[] = array( 'who' => (string) ( $r['name'] ?: $r['guest'] ?: 'Ospite' ), 'channel' => Channels::label( (string) $r['channel'] ), 'color' => (string) Settings::get( "channels.{$r['channel']}.color", '#7A6F8F' ), 'score' => null === $r['score'] ? '' : rtrim( rtrim( number_format( (float) $r['score'], 1, ',', '' ), '0' ), ',' ), 'low' => null !== $r['score'] && (float) $r['score'] < 8, 'title' => (string) $r['title'], 'good' => (string) $r['good'], 'bad' => (string) $r['bad'], 'at' => $r['reviewed_at'] ? wp_date( 'j M Y', (int) strtotime( $r['reviewed_at'] . ' UTC' ) ) : '' );
		}
		return self::ok( array( 'reviews' => $out ) );
	}

	/** @return \WP_REST_Response|\WP_Error */
	public static function site() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return self::error( 'Serve un amministratore.', 403 );
		}
		$s   = Audit::state();
		$out = array( 'bad' => array(), 'warn' => array(), 'ok' => 0 );
		foreach ( (array) ( $s['steps'] ?? array() ) as $x ) {
			foreach ( (array) $x['items'] as $i ) {
				if ( 'ok' === $i['level'] ) {
					++$out['ok'];
				} else {
					$out[ $i['level'] ][] = array( 'title' => $i['title'], 'text' => mb_substr( (string) $i['text'], 0, 400 ) );
				}
			}
		}
		return self::ok( $out + array( 'at' => empty( $s['at'] ) ? '' : wp_date( 'j M, H:i', (int) $s['at'] ), 'steps' => array_keys( \CVM\Audit\Checks::STEPS ) ) );
	}

	/** @return \WP_REST_Response|\WP_Error */
	public static function device( \WP_REST_Request $req ) {
		$do  = (string) $req->get_param( 'do' );
		$id  = sanitize_key( (string) $req->get_param( 'id' ) );
		$own = (int) ( Push::devices()[ $id ]['user'] ?? 0 ) === get_current_user_id();
		if ( in_array( $do, array( 'remove', 'test', 'status', 'diag' ), true ) && ! $own && ! current_user_can( Installer::CAP_MANAGE ) ) {
			return self::error( 'Dispositivo non trovato.', 404 );
		}
		try {
			if ( 'key' === $do ) {
				$me = Push::mine();
				if ( '' !== $me && null !== $req->get_param( 'ack' ) ) {
					Push::can_ack( $me, (bool) $req->get_param( 'ack' ) );
				}
				return self::ok( array( 'key' => Push::public_key(), 'mine' => $me, 'health' => Push::health( Push::devices()[ $me ] ?? array() ) ) + self::settings() );
			}
			if ( 'status' === $do ) {
				wp_cache_delete( 'cvm_push', 'options' ); // Il telefono può aver risposto un attimo fa, in un'altra richiesta.
				$d = Push::devices()[ $id ] ?? array();
				return self::ok( array( 'seen' => (int) ( $d['seen'] ?? 0 ), 'now' => time(), 'sent' => Push::last_line( $d ) ) );
			}
			if ( 'diag' === $do ) {
				$info = (array) $req->get_param( 'info' );
				Push::diag( $id, $info );
				if ( 'vista' === ( $info['push'] ?? '' ) ) {
					Push::confirm( $id );
				}
				return self::ok( self::settings() );
			}
			if ( 'add' === $do ) {
				$id = Push::subscribe( (array) $req->get_param( 'sub' ), (string) $req->get_param( 'label' ) );
				return self::ok( array( 'id' => $id ) + self::settings() );
			}
			if ( 'remove' === $do ) {
				Push::remove( $id );
				return self::ok( self::settings() );
			}
			if ( 'test' === $do ) {
				$r    = Push::send( array( 'title' => 'Le notifiche funzionano', 'body' => 'Da ora ti avviso qui.', 'url' => Module::url(), 'tag' => 'test', 'for' => 'all' ), '' !== $id ? array( $id ) : array() );
				return $r['ok'] ? self::ok( array( 'message' => 'Inviata: dovrebbe comparire tra poco.' ) ) : self::error( '' !== $r['error'] ? 'Non inviata: ' . $r['error'] : 'Nessun telefono collegato.', 502 );
			}
		} catch ( \Throwable $e ) {
			return self::error( $e->getMessage(), 422 );
		}
		return self::error( 'Azione sconosciuta.' );
	}

	public static function prefs( \WP_REST_Request $req ): \WP_REST_Response {
		Settings::update( array( 'app' => array( 'events' => array_values( array_intersect( array_keys( Module::EVENTS ), (array) $req->get_param( 'events' ) ) ), 'private' => (bool) $req->get_param( 'private' ) ) ) );
		return self::ok( self::settings() );
	}

	/** @return array<string,mixed> */
	public static function settings(): array {
		$all  = current_user_can( Installer::CAP_MANAGE );
		$on   = (array) Settings::get( 'app.events', array_keys( Module::EVENTS ) );
		$devs = array();
		foreach ( Push::devices() as $id => $d ) {
			if ( ! $all && (int) $d['user'] !== get_current_user_id() ) {
				continue;
			}
			$u      = get_userdata( (int) $d['user'] );
			$devs[] = array( 'id' => $id, 'label' => $d['label'], 'since' => wp_date( 'j M Y', (int) $d['since'] ), 'seen' => empty( $d['seen'] ) ? '' : wp_date( 'j M, H:i', (int) $d['seen'] ), 'health' => Push::health( $d ), 'user' => $u ? $u->user_login : '', 'sent' => Push::last_line( $d ), 'diag' => Push::diag_line( $d ) );
		}
		if ( ! $all ) {
			return array( 'events' => array(), 'private' => false, 'devices' => $devs );
		}
		return array( 'events' => array_map( static fn( $k, $l ) => array( 'id' => $k, 'label' => $l, 'on' => in_array( $k, $on, true ) ), array_keys( Module::EVENTS ), Module::EVENTS ), 'private' => (bool) Settings::get( 'app.private', false ), 'devices' => $devs );
	}
}
