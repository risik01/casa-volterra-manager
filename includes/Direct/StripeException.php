<?php
namespace CVM\Direct;

defined( 'ABSPATH' ) || exit;

/**
 * Errore restituito da Stripe, con codice e motivo del rifiuto quando ci sono.
 */
final class StripeException extends \RuntimeException {

	/**
	 * @param array<string,mixed>|null $intent PaymentIntent allegato all'errore (pagamenti fuori sessione).
	 */
	public function __construct( string $message, public string $stripe_code = '', public string $decline_code = '', public int $http_status = 0, public ?array $intent = null ) {
		parent::__construct( $message );
	}

	/**
	 * La banca chiede all'ospite di confermare (3-D Secure): serve il link di pagamento.
	 */
	public function needs_customer(): bool {
		return 'authentication_required' === $this->stripe_code || 'authentication_required' === $this->decline_code
			|| ( is_array( $this->intent ) && 'requires_action' === ( $this->intent['status'] ?? '' ) );
	}
}
