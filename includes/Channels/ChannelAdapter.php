<?php
namespace CVM\Channels;

defined( 'ABSPATH' ) || exit;

/**
 * Contratto unico per chi porta dentro le prenotazioni dei portali.
 * Oggi: Beds24 (principale) e iCal (riserva). Cambiare fornitore significa
 * scrivere un'altra classe che rispetti questo contratto.
 */
interface ChannelAdapter {

	public function id(): string;

	public function is_ready(): bool;

	public function is_simulated(): bool;

	/**
	 * Prenotazioni normalizzate (vedi Repo\Bookings::normalize) che toccano [from, to).
	 *
	 * @return array{items:array<int,array<string,mixed>>,complete:bool,uid_prefix:?string}
	 */
	public function fetch_bookings( string $from, string $to ): array;

	/**
	 * "rates", "push_rates", "blocks", "messages".
	 */
	public function supports( string $capability ): bool;
}
