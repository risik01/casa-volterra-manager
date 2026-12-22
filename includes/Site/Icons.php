<?php
namespace CVM\Site;

defined( 'ABSPATH' ) || exit;

/** Icone a tratto, disegnate per il sito: nessun carattere o file da fuori. */
final class Icons {

	public const ALL = array(
		'key'     => '<circle cx="8" cy="16" r="4"/><path d="M11 13 20 4M16 8l3 3M13.500 10.500l2 2"/>',
		'wifi'    => '<path d="M3 9.500a13 13 0 0 1 18 0M6 13a8.500 8.500 0 0 1 12 0M9 16.500a4 4 0 0 1 6 0"/><circle cx="12" cy="19.500" r=".6"/>',
		'tv'      => '<rect x="3" y="5" width="18" height="12" rx="1"/><path d="M8 21h8M12 17v4"/>',
		'fork'    => '<path d="M7 3v7a2 2 0 0 1-4 0V3M5 12v9M5 3v6M17 21v-7M17 14c-3 0-3-11 1-11v11z"/>',
		'coffee'  => '<path d="M4 9h13v6a5 5 0 0 1-5 5H9a5 5 0 0 1-5-5zM17 10h1.500a2.500 2.500 0 0 1 0 5H17M8 3v3M12 3v3"/>',
		'dish'    => '<rect x="4" y="3" width="16" height="18" rx="1"/><path d="M4 8h16M8 5.500h.01M11 5.500h.01"/><circle cx="12" cy="14.500" r="3.500"/>',
		'wash'    => '<rect x="4" y="3" width="16" height="18" rx="1"/><circle cx="12" cy="13.500" r="4.500"/><path d="M8 13.500c1.500-1.500 2.500 1 4 0s2.500-1 4 0M7.500 6h.01"/>',
		'wind'    => '<path d="M3 9h11a3 3 0 1 0-3-3M3 13h15a3 3 0 1 1-3 3M3 17h7"/>',
		'shower'  => '<path d="M5 21V6a3 3 0 0 1 6 0M7 9h8M8 13v1M11 13v1M14 13v1M8 17v1M11 17v1M14 17v1"/>',
		'fan'     => '<circle cx="12" cy="10" r="1.500"/><path d="M12 8.500C10 4 14 2 15 4s-1 4-3 4.500M13.300 10.700c4.700-.5 5 3.800 2.700 4s-3-2.300-2.700-4M10.700 10.700c-2.700 3.900-6.300 1.600-5.300-.4s3.800-1 5.300.4M12 14v6M8 21h8"/>',
		'iron'    => '<path d="M3 17h18c0-5-3-8-8-8H9M9 9V6h7M7 17c0-3 1-5 3-5h5"/>',
		'shield'  => '<path d="M12 3 5 6v5c0 5 3 8 7 10 4-2 7-5 7-10V6zM9 12l2 2 4-4"/>',
		'stairs'  => '<path d="M3 20h4v-4h4v-4h4V8h4V4h2"/>',
		'car'     => '<path d="M4 16v-3l2-5h12l2 5v3zM4 13h16M6 16v2M18 16v2"/>',
		'baby'    => '<path d="M4 11h13a6.500 6.500 0 0 1-13 0zM10.500 11V4.500A6.500 6.500 0 0 1 17 11l3-4"/><circle cx="8" cy="20" r="1.500"/><circle cx="14" cy="20" r="1.500"/>',
		'nopet'   => '<circle cx="7" cy="9" r="1.500"/><circle cx="12" cy="7" r="1.500"/><circle cx="17" cy="9" r="1.500"/><path d="M8 16c0-3 2-4.500 4-4.500s4 1.500 4 4.500-2 2-4 2-4 1-4-2zM4 21 20 3"/>',
		'area'    => '<path d="M4 9V4h5M20 15v5h-5M4 4l16 16M15 4h5v5M9 20H4v-5"/>',
		'people'  => '<circle cx="9" cy="8" r="3"/><path d="M3 20c0-4 2.500-6 6-6s6 2 6 6M16 5.500a3 3 0 0 1 0 5M18 14.500c2 .8 3 2.700 3 5.500"/>',
		'bed'     => '<path d="M3 19V6M3 15h18v4M21 15v-2a3 3 0 0 0-3-3h-7v5"/><circle cx="7" cy="11" r="2"/>',
		'bath'    => '<path d="M3 12h18v2a5 5 0 0 1-5 5H8a5 5 0 0 1-5-5zM6 12V6a2 2 0 0 1 4 0M7 19l-1 2M17 19l1 2"/>',
		'museum'  => '<path d="M3 9 12 4l9 5zM5 9v8M10 9v8M14 9v8M19 9v8M3 20h18"/>',
		'tower'   => '<path d="M8 21V8h8v13M8 8V5h2v1h1V5h2v1h1V5h2v3M11 21v-4a1 1 0 0 1 2 0v4M12 11v2M4 21h16"/>',
		'mask'    => '<path d="M4 5c5 2 11 2 16 0v7c0 5-4 8-8 8s-8-3-8-8zM8 10h2M14 10h2M9 14.500c2 1.500 4 1.500 6 0"/>',
		'pin'     => '<path d="M12 21c5-6 7-9 7-12a7 7 0 0 0-14 0c0 3 2 6 7 12z"/><circle cx="12" cy="9" r="2.500"/>',
		'mail'    => '<rect x="3" y="5" width="18" height="14" rx="1"/><path d="m3 7 9 6 9-6"/>',
		'chat'    => '<path d="M4 20l1.500-4A8 8 0 1 1 8 19zM9 11h6M9 14h4"/>',
		'left'    => '<path d="m15 5-7 7 7 7"/>',
		'right'   => '<path d="m9 5 7 7-7 7"/>',
		'pause'   => '<path d="M9 6v12M15 6v12"/>',
		'play'    => '<path d="M8 5v14l11-7z"/>',
		'close'   => '<path d="m6 6 12 12M18 6 6 18"/>',
		'menu'    => '<path d="M4 7h16M4 12h16M4 17h16"/>',
	);

	public static function get( string $k ): string {
		return '<svg class="i" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.600" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">' . ( self::ALL[ $k ] ?? self::ALL['shield'] ) . '</svg>';
	}
}
