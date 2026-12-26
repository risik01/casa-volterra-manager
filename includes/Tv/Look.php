<?php
namespace CVM\Tv;

use CVM\Settings;

defined( 'ABSPATH' ) || exit;

/** Veste con la grafica del sito la chat di Sofia, quella che si apre dal QR sulla TV. Il programma della chat resta com'è. */
final class Look {

	public static function init(): void {
		add_action( 'template_redirect', static function (): void {
			if ( '1' === (string) get_query_var( 'cv_tv_chat', '0' ) ) {
				ob_start( array( self::class, 'dress' ) );
			}
		}, 0 );
	}

	public static function dress( string $h ): string {
		if ( str_contains( $h, 'id="cv-chat-app"' ) ) {
			$h = strtr( $h, array( '🏠' => '', '<h2>👋 ' => '<h2>', '📄 ' => '', '#1a1a2e">' => '#234b5e">' ) );
			return str_replace( '</head>', '<meta name="robots" content="noindex,nofollow"><style>' . self::css() . '</style></head>', $h );
		}
		if ( str_contains( $h, 'Accesso non autorizzato' ) || str_contains( $h, 'Chat non disponibile' ) ) {
			return self::closed();
		}
		return $h;
	}

	private static function fonts(): string {
		$u = CVM_URL . 'assets/site/';
		return "@font-face{font-family:Oswald;src:url({$u}oswald.woff2) format('woff2');font-weight:200 700;font-display:swap}@font-face{font-family:Roboto;src:url({$u}roboto.woff2) format('woff2');font-weight:100 900;font-display:swap}";
	}

	private static function css(): string {
		$face = "url(\"data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 24 24' fill='none' stroke='white' stroke-width='1.6' stroke-linecap='round' stroke-linejoin='round'%3E%3Cpath d='M7 21V8h10v13M5 21h14M7 8V4h2v2h2V4h2v2h2V4h2v4M11 21v-4h2v4M12 11v2'/%3E%3C/svg%3E\")";
		return self::fonts() . "html,body{background:#f1f1f1;color:#222;font-family:Roboto,system-ui,sans-serif}
#cv-chat-app{height:100dvh;max-width:620px;box-shadow:0 12px 40px rgba(20,40,50,.16)}
#cv-chat-header{background:#234b5e;box-shadow:none;padding:14px 16px;padding-top:max(14px,env(safe-area-inset-top))}
#cv-chat-header>button{width:44px!important;height:44px!important;border-radius:3px!important}
.cv-avatar,.cv-msg-avatar{background:#008a35 {$face} center/62% no-repeat;border-radius:3px}
.cv-header-info h1{font:500 1.35rem/1.2 Oswald,sans-serif;margin:0}.cv-header-info p{font-size:.9rem;opacity:.9}.cv-search-badge{display:none}.cv-status-dot{background:#7fd6a0;box-shadow:none;animation:none}
#cv-session-info{display:none}
#cv-chat-messages{padding:20px 16px;gap:14px}
.cv-welcome{background:#fff;border:0;border-radius:0;padding:10px 0 18px;text-align:left}.cv-welcome h2{font:600 1.7rem/1.2 Oswald,sans-serif;color:#222}.cv-welcome p{font-size:1rem;color:#55595c}
.cv-chips{justify-content:flex-start;gap:8px;margin-top:16px}.cv-chip{border:2px solid #008a35;border-radius:3px;color:#008a35;font:500 .95rem/1.3 Roboto,sans-serif;padding:10px 14px;min-height:44px}.cv-chip:hover,.cv-chip:active{background:#008a35;border-color:#008a35;color:#fff}
.cv-bubble{border-radius:4px;font-size:1rem;box-shadow:none}.cv-msg.bot .cv-bubble,.cv-typing .cv-bubble{background:#f1f1f1;border-bottom-left-radius:0}.cv-msg.user .cv-bubble{background:#234b5e;border-bottom-right-radius:0}.cv-msg-time{font-size:.78rem;color:#6d7376}
.cv-bubble a{color:#008a35!important;border-color:#008a35!important;background:#fff!important;border-radius:3px!important}
.cv-error{border-radius:4px;font-size:.95rem;color:#a8322a}
#cv-chat-input-area{padding:12px 14px;padding-bottom:max(12px,env(safe-area-inset-bottom));align-items:center}
#cv-chat-input{border:1px solid #b9bec1;border-radius:3px;font-size:16px;min-height:48px;padding:12px 14px}#cv-chat-input:focus{border-color:#008a35;outline:2px solid #00a03a}
#cv-chat-send{width:48px;height:48px;border-radius:3px;background:#008a35}
@media (prefers-reduced-motion:reduce){*{animation:none!important;transition:none!important}}";
	}

	private static function closed(): string {
		$n  = (string) preg_replace( '/\D/', '', (string) Settings::get( 'property.phone', '' ) );
		$wa = '' !== $n ? '<a href="' . esc_url( 'https://wa.me/' . ( strlen( $n ) <= 10 ? '39' . $n : $n ) ) . '">Scriveteci su WhatsApp</a>' : '';
		return '<!doctype html><html lang="it"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex"><title>Chat di Casa Volterra</title><style>' . self::fonts() . 'body{margin:0;min-height:100dvh;display:grid;place-items:center;background:#234b5e;color:#fff;font:1.1rem/1.6 Roboto,system-ui,sans-serif;text-align:center}main{max-width:28em;padding:32px 24px}h1{font:600 2.2rem/1.2 Oswald,sans-serif;margin:0 0 .5em}p{margin:0 0 1em}[lang=en]{opacity:.85}a{display:inline-block;margin-top:.6em;padding:12px 24px;border-radius:3px;background:#008a35;color:#fff;font-weight:500;text-decoration:none}</style></head><body><main><h1>La chat si apre dalla TV</h1><p>Inquadrate il QR sullo schermo di casa: vi porta qui, già pronta.</p><p lang="en">Scan the QR code on the TV at home to open the chat.</p>' . $wa . '</main></body></html>';
	}
}
