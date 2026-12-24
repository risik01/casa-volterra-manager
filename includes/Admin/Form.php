<?php
namespace CVM\Admin;

use CVM\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Disegna i campi delle impostazioni a partire dallo schema.
 */
final class Form {

	public static function name( string $path ): string {
		$parts = explode( '.', $path );
		return 'cvm[' . implode( '][', $parts ) . ']';
	}

	public static function id( string $path ): string {
		return 'cvm-' . str_replace( '.', '-', $path );
	}

	/**
	 * Apre un form di salvataggio per un gruppo di voci.
	 *
	 * @param string[] $paths
	 */
	public static function open( string $section, array $paths, string $redirect_page ): void {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="cvm-form">';
		echo '<input type="hidden" name="action" value="cvm_save_settings">';
		echo '<input type="hidden" name="cvm_section" value="' . esc_attr( $section ) . '">';
		echo '<input type="hidden" name="cvm_paths" value="' . esc_attr( implode( ',', $paths ) ) . '">';
		echo '<input type="hidden" name="cvm_redirect" value="' . esc_attr( $redirect_page ) . '">';
		wp_nonce_field( 'cvm_save_settings' );
	}

	public static function close( string $button = 'Salva' ): void {
		echo '<p class="submit"><button type="submit" class="button button-primary">' . esc_html( $button ) . '</button></p></form>';
	}

	/**
	 * @param string[] $paths
	 */
	public static function table( array $paths ): void {
		echo '<table class="form-table cvm-form-table" role="presentation"><tbody>';
		foreach ( $paths as $p ) {
			self::row( $p );
		}
		echo '</tbody></table>';
	}

	public static function row( string $path ): void {
		$schema = Settings::schema();
		if ( ! isset( $schema[ $path ] ) ) {
			return;
		}
		$def = $schema[ $path ];
		echo '<tr><th scope="row"><label for="' . esc_attr( self::id( $path ) ) . '">' . esc_html( $def['label'] ?? $path ) . '</label></th><td>';
		self::control( $path, $def );
		if ( ! empty( $def['help'] ) ) {
			echo '<p class="description">' . esc_html( $def['help'] ) . '</p>';
		}
		echo '</td></tr>';
	}

	/**
	 * @param array<string,mixed> $def
	 */
	public static function control( string $path, array $def ): void {
		$value = Settings::get( $path, $def['default'] );
		$name  = self::name( $path );
		$id    = self::id( $path );
		switch ( $def['type'] ) {
			case 'bool':
				echo '<input type="hidden" name="' . esc_attr( $name ) . '" value="0">';
				echo '<label class="cvm-switch"><input type="checkbox" id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '" value="1" ' . checked( (bool) $value, true, false ) . '><span class="cvm-switch-ui" aria-hidden="true"></span></label>';
				break;
			case 'int':
			case 'float':
				printf(
					'<input type="number" class="small-text" id="%s" name="%s" value="%s" %s %s step="%s">',
					esc_attr( $id ),
					esc_attr( $name ),
					esc_attr( (string) $value ),
					isset( $def['min'] ) ? 'min="' . esc_attr( (string) $def['min'] ) . '"' : '',
					isset( $def['max'] ) ? 'max="' . esc_attr( (string) $def['max'] ) . '"' : '',
					esc_attr( (string) ( $def['step'] ?? ( 'float' === $def['type'] ? '0.01' : '1' ) ) )
				);
				if ( ! empty( $def['unit'] ) ) {
					echo ' <span class="cvm-unit">' . esc_html( $def['unit'] ) . '</span>';
				}
				break;
			case 'color':
				printf( '<input type="color" class="cvm-color" id="%s" name="%s" value="%s">', esc_attr( $id ), esc_attr( $name ), esc_attr( (string) $value ) );
				break;
			case 'time':
				printf( '<input type="time" id="%s" name="%s" value="%s">', esc_attr( $id ), esc_attr( $name ), esc_attr( (string) $value ) );
				break;
			case 'date':
				printf( '<input type="date" id="%s" name="%s" value="%s">', esc_attr( $id ), esc_attr( $name ), esc_attr( (string) $value ) );
				break;
			case 'url':
				printf( '<input type="url" class="regular-text code" id="%s" name="%s" value="%s" placeholder="https://">', esc_attr( $id ), esc_attr( $name ), esc_attr( (string) $value ) );
				break;
			case 'select':
				echo '<select id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '">';
				foreach ( $def['options'] as $k => $label ) {
					echo '<option value="' . esc_attr( (string) $k ) . '" ' . selected( (string) $value, (string) $k, false ) . '>' . esc_html( $label ) . '</option>';
				}
				echo '</select>';
				break;
			case 'multi':
				echo '<fieldset id="' . esc_attr( $id ) . '">';
				foreach ( $def['options'] as $k => $label ) {
					echo '<label class="cvm-check"><input type="checkbox" name="' . esc_attr( $name ) . '[]" value="' . esc_attr( (string) $k ) . '" ' . checked( in_array( (string) $k, array_map( 'strval', (array) $value ), true ), true, false ) . '> ' . esc_html( $label ) . '</label>';
				}
				echo '</fieldset>';
				break;
			case 'textarea':
				printf( '<textarea class="large-text" rows="%d" id="%s" name="%s">%s</textarea>', strlen( (string) $value ) > 1500 ? 24 : 4, esc_attr( $id ), esc_attr( $name ), esc_textarea( (string) $value ) );
				break;
			case 'key':
				printf( '<code>%s</code>', esc_html( (string) $value ) );
				break;
			case 'feeds':
				self::feeds( $name, (array) $value );
				break;
			case 'email':
				printf( '<input type="email" class="regular-text" id="%s" name="%s" value="%s">', esc_attr( $id ), esc_attr( $name ), esc_attr( (string) $value ) );
				break;
			case 'page':
				echo wp_dropdown_pages( // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
					array(
						'name'              => $name,
						'id'                => $id,
						'selected'          => (int) $value,
						'show_option_none'  => '— Nessuna —',
						'option_none_value' => '0',
						'echo'              => 0,
					)
				);
				if ( (int) $value ) {
					echo ' <a href="' . esc_url( (string) get_permalink( (int) $value ) ) . '" target="_blank" rel="noopener">Apri</a>';
				}
				break;
			case 'css':
				printf( '<textarea class="large-text code" rows="8" id="%s" name="%s" spellcheck="false">%s</textarea>', esc_attr( $id ), esc_attr( $name ), esc_textarea( (string) $value ) );
				break;
			case 'domains':
				printf( '<textarea class="regular-text code" rows="3" id="%s" name="%s" spellcheck="false" placeholder="www.esempio.it">%s</textarea>', esc_attr( $id ), esc_attr( $name ), esc_textarea( (string) $value ) );
				break;
			case 'extras':
				self::extras( $name, (array) $value );
				break;
			case 'seasons':
				self::seasons( $name, (array) $value );
				break;
			case 'promos':
				self::promos( $name, (array) $value );
				break;
			default:
				printf( '<input type="text" class="regular-text" id="%s" name="%s" value="%s">', esc_attr( $id ), esc_attr( $name ), esc_attr( (string) $value ) );
		}
	}

	/**
	 * Righe ripetibili: l'ultima è il modello vuoto, "Aggiungi" la clona.
	 *
	 * @param array<int,array<string,mixed>> $rows
	 * @param array<string,mixed>            $blank
	 */
	private static function repeater( string $name, string $class, array $headers, array $rows, array $blank, callable $cells ): void {
		$rows   = array_values( $rows );
		$rows[] = $blank;
		echo '<div class="cvm-rep ' . esc_attr( $class ) . '" data-name="' . esc_attr( $name ) . '"><table class="widefat cvm-table cvm-rep-table"><thead><tr>';
		foreach ( $headers as $h ) {
			echo '<th>' . esc_html( $h ) . '</th>';
		}
		echo '<th></th></tr></thead><tbody>';
		foreach ( $rows as $i => $row ) {
			$tpl = $i === count( $rows ) - 1;
			echo '<tr class="cvm-rep-row' . ( $tpl ? ' is-template' : '' ) . '"' . ( $tpl ? ' hidden' : '' ) . ' data-index="' . (int) $i . '">';
			$cells( $name . '[' . (int) $i . ']', $row, $tpl );
			echo '<td><button type="button" class="button-link cvm-rep-remove">Rimuovi</button></td></tr>';
		}
		echo '</tbody></table><p><button type="button" class="button" data-cvm-add-row>+ Aggiungi</button></p></div>';
	}

	/**
	 * @param array<int,array<string,mixed>> $extras
	 */
	private static function extras( string $name, array $extras ): void {
		$units = array(
			'stay'        => 'a soggiorno',
			'night'       => 'a notte',
			'guest'       => 'a persona',
			'guest_night' => 'a persona a notte',
		);
		self::repeater(
			$name,
			'cvm-rep-extras',
			array( 'Nome', 'Nome in inglese', 'Prezzo', 'Si paga', 'Quantità max', 'Attivo' ),
			$extras,
			array(
				'id'      => '',
				'name'    => '',
				'name_en' => '',
				'price'   => '',
				'unit'    => 'stay',
				'max'     => 1,
				'active'  => true,
			),
			static function ( string $n, array $x, bool $tpl ) use ( $units ): void {
				echo '<td><input type="hidden" name="' . esc_attr( $n ) . '[id]" value="' . esc_attr( (string) $x['id'] ) . '"><input type="text" class="cvm-rep-key" placeholder="Colazione" name="' . esc_attr( $n ) . '[name]" value="' . esc_attr( (string) $x['name'] ) . '"' . ( $tpl ? ' disabled' : '' ) . '></td>';
				echo '<td><input type="text" placeholder="Breakfast" name="' . esc_attr( $n ) . '[name_en]" value="' . esc_attr( (string) $x['name_en'] ) . '"' . ( $tpl ? ' disabled' : '' ) . '></td>';
				echo '<td><input type="number" class="small-text" min="0" step="0.5" name="' . esc_attr( $n ) . '[price]" value="' . esc_attr( (string) $x['price'] ) . '"' . ( $tpl ? ' disabled' : '' ) . '></td>';
				echo '<td><select name="' . esc_attr( $n ) . '[unit]"' . ( $tpl ? ' disabled' : '' ) . '>';
				foreach ( $units as $k => $l ) {
					echo '<option value="' . esc_attr( $k ) . '" ' . selected( $x['unit'], $k, false ) . '>' . esc_html( $l ) . '</option>';
				}
				echo '</select></td>';
				echo '<td><input type="number" class="small-text" min="1" max="20" name="' . esc_attr( $n ) . '[max]" value="' . esc_attr( (string) $x['max'] ) . '"' . ( $tpl ? ' disabled' : '' ) . '></td>';
				echo '<td><input type="checkbox" value="1" name="' . esc_attr( $n ) . '[active]" ' . checked( ! empty( $x['active'] ), true, false ) . ( $tpl ? ' disabled' : '' ) . '></td>';
			}
		);
		echo '<p class="description">"A persona" usa il numero di ospiti (adulti e bambini). La quantità massima vale per gli extra a soggiorno o a notte (per esempio 2 biciclette).</p>';
	}

	/**
	 * @param array<int,array<string,mixed>> $seasons
	 */
	private static function seasons( string $name, array $seasons ): void {
		self::repeater(
			$name,
			'cvm-rep-seasons',
			array( 'Nome', 'Dal (gg/mm)', 'Al (gg/mm)', 'Prezzo base', 'Minimo', 'Massimo', 'Soggiorno minimo' ),
			$seasons,
			array(
				'name'     => '',
				'from'     => '',
				'to'       => '',
				'base'     => '',
				'min'      => '',
				'max'      => '',
				'min_stay' => '',
			),
			static function ( string $n, array $x, bool $tpl ): void {
				$dis = $tpl ? ' disabled' : '';
				$dm  = static fn( $v ) => preg_match( '/^(\d{2})-(\d{2})$/', (string) $v, $m ) ? $m[2] . '/' . $m[1] : (string) $v;
				echo '<td><input type="text" class="cvm-rep-key" placeholder="Alta stagione" name="' . esc_attr( $n ) . '[name]" value="' . esc_attr( (string) $x['name'] ) . '"' . $dis . '></td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				echo '<td><input type="text" class="small-text" placeholder="15/06" pattern="\d{1,2}/\d{1,2}" name="' . esc_attr( $n ) . '[from]" value="' . esc_attr( $dm( $x['from'] ) ) . '"' . $dis . '></td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				echo '<td><input type="text" class="small-text" placeholder="15/09" pattern="\d{1,2}/\d{1,2}" name="' . esc_attr( $n ) . '[to]" value="' . esc_attr( $dm( $x['to'] ) ) . '"' . $dis . '></td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				foreach ( array( 'base', 'min', 'max' ) as $k ) {
					$v = (float) ( $x[ $k ] ?: 0 ) > 0 ? (string) $x[ $k ] : '';
					echo '<td><input type="number" class="small-text" min="0" step="1" placeholder="—" name="' . esc_attr( $n . '[' . $k . ']' ) . '" value="' . esc_attr( $v ) . '"' . $dis . '></td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				}
				$ms = (int) ( $x['min_stay'] ?: 0 ) > 0 ? (string) $x['min_stay'] : '';
				echo '<td><input type="number" class="small-text" min="0" max="30" placeholder="—" name="' . esc_attr( $n ) . '[min_stay]" value="' . esc_attr( $ms ) . '"' . $dis . '></td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			}
		);
		echo '<p class="description">Vale la prima stagione che contiene il giorno. Un periodo può scavalcare l\'anno (per esempio dal 20/12 al 06/01). I campi vuoti prendono i valori generali.</p>';
	}

	/**
	 * @param array<int,array<string,mixed>> $promos
	 */
	private static function promos( string $name, array $promos ): void {
		self::repeater(
			$name,
			'cvm-rep-promos',
			array( 'Codice', 'Tipo', 'Valore', 'Da notti', 'Valido fino al', 'Usi max', 'Usato', 'Attivo' ),
			$promos,
			array(
				'code'        => '',
				'type'        => 'percent',
				'value'       => '',
				'min_nights'  => 0,
				'valid_until' => '',
				'max_uses'    => 0,
				'active'      => true,
			),
			static function ( string $n, array $p, bool $tpl ): void {
				$dis = $tpl ? ' disabled' : '';
				echo '<td><input type="text" class="cvm-rep-key code" placeholder="AMICI10" style="text-transform:uppercase" name="' . esc_attr( $n ) . '[code]" value="' . esc_attr( (string) $p['code'] ) . '"' . $dis . '></td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				echo '<td><select name="' . esc_attr( $n ) . '[type]"' . $dis . '><option value="percent" ' . selected( $p['type'], 'percent', false ) . '>%</option><option value="amount" ' . selected( $p['type'], 'amount', false ) . '>importo fisso</option></select></td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				echo '<td><input type="number" class="small-text" min="0" step="0.5" name="' . esc_attr( $n ) . '[value]" value="' . esc_attr( (string) $p['value'] ) . '"' . $dis . '></td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				echo '<td><input type="number" class="small-text" min="0" max="60" name="' . esc_attr( $n ) . '[min_nights]" value="' . esc_attr( (string) $p['min_nights'] ) . '"' . $dis . '></td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				echo '<td><input type="date" name="' . esc_attr( $n ) . '[valid_until]" value="' . esc_attr( (string) $p['valid_until'] ) . '"' . $dis . '></td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				echo '<td><input type="number" class="small-text" min="0" name="' . esc_attr( $n ) . '[max_uses]" value="' . esc_attr( (string) $p['max_uses'] ) . '"' . $dis . '></td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				echo '<td>' . ( '' !== (string) $p['code'] ? (int) \CVM\Repo\Bookings::promo_uses( (string) $p['code'] ) : '—' ) . '</td>';
				echo '<td><input type="checkbox" value="1" name="' . esc_attr( $n ) . '[active]" ' . checked( ! empty( $p['active'] ), true, false ) . $dis . '></td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			}
		);
		echo '<p class="description">Lo sconto si applica al soggiorno (non a pulizie ed extra). Usi max 0 = illimitati. Il campo per il codice compare nel modulo solo se c\'è almeno un codice attivo.</p>';
	}

	/**
	 * @param array<int,array<string,string>> $feeds
	 */
	private static function feeds( string $name, array $feeds ): void {
		$channels = Settings::channels();
		unset( $channels['block'] );
		$rows   = $feeds ? $feeds : array();
		$rows[] = array(
			'channel' => 'airbnb',
			'url'     => '',
			'label'   => '',
		);
		echo '<div class="cvm-feeds" data-name="' . esc_attr( $name ) . '">';
		foreach ( array_values( $rows ) as $i => $f ) {
			$is_template = $i === count( $rows ) - 1;
			echo '<div class="cvm-feed-row' . ( $is_template ? ' cvm-feed-new' : '' ) . '">';
			echo '<select name="' . esc_attr( $name ) . '[' . (int) $i . '][channel]" aria-label="Canale">';
			foreach ( $channels as $key => $c ) {
				echo '<option value="' . esc_attr( $key ) . '" ' . selected( $f['channel'] ?? '', $key, false ) . '>' . esc_html( $c['label'] ) . '</option>';
			}
			echo '</select>';
			echo '<input type="text" class="cvm-feed-label" placeholder="Nome (facoltativo)" name="' . esc_attr( $name ) . '[' . (int) $i . '][label]" value="' . esc_attr( $f['label'] ?? '' ) . '">';
			echo '<input type="url" class="cvm-feed-url code" placeholder="https://…/calendar.ics" name="' . esc_attr( $name ) . '[' . (int) $i . '][url]" value="' . esc_attr( $f['url'] ?? '' ) . '">';
			if ( ! $is_template ) {
				echo '<button type="button" class="button-link cvm-feed-remove" aria-label="Rimuovi">Rimuovi</button>';
			}
			echo '</div>';
		}
		echo '<p class="description">Per aggiungere un calendario compila l\'ultima riga e salva. Per toglierne uno svuota l\'indirizzo o premi Rimuovi.</p>';
		echo '</div>';
	}
}
