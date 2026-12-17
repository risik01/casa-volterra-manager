<?php
namespace CVM\Direct;

defined( 'ABSPATH' ) || exit;

/**
 * Errore mostrato all'ospite: codice (per il testo tradotto), campi da evidenziare,
 * eventuale preventivo aggiornato.
 */
final class DirectException extends \RuntimeException {

	/**
	 * @param array<string,string>     $fields Campo → messaggio.
	 * @param array<string,mixed>|null $quote
	 * @param array<int,array<string,string>> $errors Errori del preventivo.
	 */
	public function __construct( string $message, public string $error_code = 'generic', public array $fields = array(), public ?array $quote = null, public array $errors = array(), public int $http_status = 400 ) {
		parent::__construct( $message );
	}
}
