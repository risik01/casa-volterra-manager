<?php
namespace CVM\Checkin;

defined( 'ABSPATH' ) || exit;

/** Testi della pagina di check-in. Colonne: it, en, de, fr, es, nl. */
final class Texts {

	private const L = array( 'it', 'en', 'de', 'fr', 'es', 'nl' );
	private const T = array(
		'title'         => array( 'Check-in online', 'Online check-in', 'Online-Check-in', 'Enregistrement en ligne', 'Registro online', 'Online inchecken' ),
		'intro'         => array( 'La legge italiana chiede di registrare ogni persona che dorme in casa. Bastano pochi minuti: tieni a portata di mano i documenti.', 'Italian law requires every person staying in the house to be registered. It only takes a few minutes: keep your ID documents at hand.', 'Nach italienischem Recht muss jede übernachtende Person angemeldet werden. Es dauert nur wenige Minuten: Halten Sie die Ausweise bereit.', 'La loi italienne exige l\'enregistrement de chaque personne qui dort dans le logement. Quelques minutes suffisent : gardez vos pièces d\'identité à portée de main.', 'La ley italiana exige registrar a cada persona que duerme en la casa. Solo lleva unos minutos: ten a mano los documentos.', 'Volgens de Italiaanse wet moet iedereen die in het huis slaapt worden geregistreerd. Het duurt maar een paar minuten: houd de identiteitsbewijzen bij de hand.' ),
		'step1'         => array( 'Ospiti', 'Guests', 'Gäste', 'Voyageurs', 'Huéspedes', 'Gasten' ),
		'step2'         => array( 'Tassa di soggiorno', 'Tourist tax', 'Kurtaxe', 'Taxe de séjour', 'Tasa turística', 'Toeristenbelasting' ),
		'step3'         => array( 'Riconoscimento', 'Identification', 'Identifizierung', 'Identification', 'Identificación', 'Identificatie' ),
		'party'         => array( 'Come viaggiate?', 'How are you travelling?', 'Wie reisen Sie?', 'Comment voyagez-vous ?', '¿Cómo viajáis?', 'Hoe reizen jullie?' ),
		'family'        => array( 'Famiglia o coppia', 'Family or couple', 'Familie oder Paar', 'Famille ou couple', 'Familia o pareja', 'Gezin of stel' ),
		'group'         => array( 'Gruppo di amici', 'Group of friends', 'Freundesgruppe', 'Groupe d\'amis', 'Grupo de amigos', 'Groep vrienden' ),
		'main'          => array( 'Ospite principale (con documento)', 'Main guest (with ID document)', 'Hauptgast (mit Ausweis)', 'Voyageur principal (avec pièce d\'identité)', 'Huésped principal (con documento)', 'Hoofdgast (met identiteitsbewijs)' ),
		'guest'         => array( 'Ospite {n}', 'Guest {n}', 'Gast {n}', 'Voyageur {n}', 'Huésped {n}', 'Gast {n}' ),
		'add'           => array( 'Aggiungi una persona', 'Add a person', 'Person hinzufügen', 'Ajouter une personne', 'Añadir una persona', 'Persoon toevoegen' ),
		'remove'        => array( 'Togli', 'Remove', 'Entfernen', 'Retirer', 'Quitar', 'Verwijderen' ),
		'first'         => array( 'Nome', 'First name', 'Vorname', 'Prénom', 'Nombre', 'Voornaam' ),
		'last'          => array( 'Cognome', 'Last name', 'Nachname', 'Nom', 'Apellidos', 'Achternaam' ),
		'as_doc'        => array( 'come sul documento', 'as on the document', 'wie im Ausweis', 'comme sur la pièce d\'identité', 'como en el documento', 'zoals op het document' ),
		'sex'           => array( 'Sesso', 'Sex', 'Geschlecht', 'Sexe', 'Sexo', 'Geslacht' ),
		'M'             => array( 'Maschio', 'Male', 'Männlich', 'Masculin', 'Hombre', 'Man' ),
		'F'             => array( 'Femmina', 'Female', 'Weiblich', 'Féminin', 'Mujer', 'Vrouw' ),
		'birth'         => array( 'Data di nascita', 'Date of birth', 'Geburtsdatum', 'Date de naissance', 'Fecha de nacimiento', 'Geboortedatum' ),
		'citizenship'   => array( 'Cittadinanza', 'Citizenship', 'Staatsangehörigkeit', 'Nationalité', 'Nacionalidad', 'Nationaliteit' ),
		'birth_country' => array( 'Paese di nascita', 'Country of birth', 'Geburtsland', 'Pays de naissance', 'País de nacimiento', 'Geboorteland' ),
		'town'          => array( 'Comune italiano', 'Italian town', 'Italienische Gemeinde', 'Commune italienne', 'Municipio italiano', 'Italiaanse gemeente' ),
		'prov'          => array( 'Provincia (sigla)', 'Province (2 letters)', 'Provinz (2 Buchstaben)', 'Province (2 lettres)', 'Provincia (2 letras)', 'Provincie (2 letters)' ),
		'doc'           => array( 'Documento', 'Document', 'Ausweisart', 'Pièce d\'identité', 'Documento', 'Document' ),
		'passport'      => array( 'Passaporto', 'Passport', 'Reisepass', 'Passeport', 'Pasaporte', 'Paspoort' ),
		'id'            => array( 'Carta d\'identità', 'Identity card', 'Personalausweis', 'Carte d\'identité', 'Documento de identidad', 'Identiteitskaart' ),
		'licence'       => array( 'Patente di guida', 'Driving licence', 'Führerschein', 'Permis de conduire', 'Permiso de conducir', 'Rijbewijs' ),
		'num'           => array( 'Numero del documento', 'Document number', 'Ausweisnummer', 'Numéro de la pièce', 'Número del documento', 'Documentnummer' ),
		'doc_country'   => array( 'Paese che lo ha rilasciato', 'Issuing country', 'Ausstellungsland', 'Pays de délivrance', 'País de expedición', 'Land van afgifte' ),
		'exempt'        => array( 'Esenzione dalla tassa di soggiorno', 'Tourist tax exemption', 'Befreiung von der Kurtaxe', 'Exonération de la taxe de séjour', 'Exención de la tasa turística', 'Vrijstelling toeristenbelasting' ),
		'ex_none'       => array( 'Nessuna', 'None', 'Keine', 'Aucune', 'Ninguna', 'Geen' ),
		'ex_resident'   => array( 'Residente a Volterra', 'Resident of Volterra', 'Wohnhaft in Volterra', 'Résident de Volterra', 'Residente en Volterra', 'Inwoner van Volterra' ),
		'ex_hospital'   => array( 'Assiste una persona ricoverata', 'Caring for a hospital patient', 'Betreut eine Person im Krankenhaus', 'Accompagne une personne hospitalisée', 'Acompaña a una persona hospitalizada', 'Begeleidt een ziekenhuispatiënt' ),
		'ex_group'      => array( 'Autista, accompagnatore turistico o docente di un gruppo', 'Bus driver, tour leader or teacher with a group', 'Busfahrer, Reiseleiter oder Lehrkraft einer Gruppe', 'Chauffeur, accompagnateur ou enseignant d\'un groupe', 'Conductor, guía o docente de un grupo', 'Buschauffeur, reisleider of docent van een groep' ),
		'ex_student'    => array( 'Studente in un corso accreditato', 'Student on an accredited course', 'Studierende in einem anerkannten Kurs', 'Étudiant d\'une formation accréditée', 'Estudiante de un curso acreditado', 'Student van een erkende opleiding' ),
		'ex_note'       => array( 'Ti chiederemo il certificato. I bambini esenti sono riconosciuti da soli.', 'We will ask you for the certificate. Exempt children are recognised automatically.', 'Wir bitten Sie um den Nachweis. Befreite Kinder werden automatisch erkannt.', 'Nous vous demanderons le justificatif. Les enfants exonérés sont reconnus automatiquement.', 'Te pediremos el certificado. Los niños exentos se reconocen automáticamente.', 'We vragen je om het bewijs. Vrijgestelde kinderen worden automatisch herkend.' ),
		'confirm'       => array( 'Confermo che i dati sono corretti. Servono per gli obblighi di legge verso la Polizia di Stato e il Comune, sono conservati cifrati e poi cancellati.', 'I confirm that the details are correct. They are needed for legal obligations towards the State Police and the Municipality, are stored encrypted and then deleted.', 'Ich bestätige, dass die Angaben richtig sind. Sie sind für die gesetzlichen Meldepflichten gegenüber Polizei und Gemeinde nötig, werden verschlüsselt gespeichert und danach gelöscht.', 'Je confirme que les données sont exactes. Elles sont nécessaires aux obligations légales envers la Police d\'État et la commune, conservées chiffrées puis supprimées.', 'Confirmo que los datos son correctos. Son necesarios para las obligaciones legales con la Policía y el Ayuntamiento, se guardan cifrados y después se eliminan.', 'Ik bevestig dat de gegevens kloppen. Ze zijn nodig voor wettelijke verplichtingen tegenover de politie en de gemeente, worden versleuteld bewaard en daarna verwijderd.' ),
		'privacy'       => array( 'Informativa privacy', 'Privacy notice', 'Datenschutzhinweise', 'Politique de confidentialité', 'Aviso de privacidad', 'Privacyverklaring' ),
		'send'          => array( 'Invia i dati', 'Send details', 'Daten senden', 'Envoyer les données', 'Enviar los datos', 'Gegevens versturen' ),
		'wait'          => array( 'Un momento…', 'One moment…', 'Einen Moment…', 'Un instant…', 'Un momento…', 'Een moment…' ),
		'done1'         => array( '{n} persone registrate.', '{n} guests registered.', '{n} Personen angemeldet.', '{n} personnes enregistrées.', '{n} personas registradas.', '{n} personen geregistreerd.' ),
		'fix'           => array( 'C\'è un errore? Scrivici e riapriamo il modulo.', 'Something wrong? Message us and we will reopen the form.', 'Etwas ist falsch? Schreiben Sie uns, wir öffnen das Formular wieder.', 'Une erreur ? Écrivez-nous et nous rouvrirons le formulaire.', '¿Hay un error? Escríbenos y volveremos a abrir el formulario.', 'Klopt er iets niet? Stuur ons een bericht, dan openen we het formulier opnieuw.' ),
		'tax'           => array( 'Tassa di soggiorno', 'Tourist tax', 'Kurtaxe', 'Taxe de séjour', 'Tasa turística', 'Toeristenbelasting' ),
		'tax_line'      => array( '{p} persone × {n} notti × {r}', '{p} guests × {n} nights × {r}', '{p} Personen × {n} Nächte × {r}', '{p} personnes × {n} nuits × {r}', '{p} personas × {n} noches × {r}', '{p} personen × {n} nachten × {r}' ),
		'tax_pay'       => array( 'Paga {a} con carta', 'Pay {a} by card', '{a} mit Karte zahlen', 'Payer {a} par carte', 'Pagar {a} con tarjeta', '{a} met kaart betalen' ),
		'tax_paid'      => array( 'Pagata: {a}.', 'Paid: {a}.', 'Bezahlt: {a}.', 'Payée : {a}.', 'Pagada: {a}.', 'Betaald: {a}.' ),
		'tax_zero'      => array( 'Non devi pagare nulla.', 'Nothing to pay.', 'Es ist nichts zu zahlen.', 'Rien à payer.', 'No tienes que pagar nada.', 'Je hoeft niets te betalen.' ),
		'tax_portal'    => array( 'La incassa già il portale su cui hai prenotato.', 'Already collected by the site you booked on.', 'Wird bereits von Ihrem Buchungsportal erhoben.', 'Déjà perçue par la plateforme de réservation.', 'Ya la cobra la plataforma donde reservaste.', 'Wordt al geïnd door het platform waar je hebt geboekt.' ),
		'tax_manual'    => array( 'Importo da pagare: {a}. Scrivici per accordarci.', 'Amount due: {a}. Message us to arrange payment.', 'Zu zahlen: {a}. Schreiben Sie uns, um die Zahlung zu vereinbaren.', 'Montant dû : {a}. Écrivez-nous pour convenir du paiement.', 'Importe a pagar: {a}. Escríbenos para acordar el pago.', 'Te betalen: {a}. Stuur ons een bericht om de betaling af te spreken.' ),
		'tax_check'     => array( 'Stiamo verificando il pagamento: ricarica la pagina tra poco.', 'We are checking your payment: reload the page shortly.', 'Wir prüfen Ihre Zahlung: Laden Sie die Seite gleich neu.', 'Nous vérifions votre paiement : rechargez la page dans un instant.', 'Estamos verificando el pago: recarga la página en breve.', 'We controleren je betaling: laad de pagina zo opnieuw.' ),
		'id_todo'       => array( 'Prima di darti il codice per entrare dobbiamo vederti in una breve videochiamata, con il documento in mano: lo chiede la legge. Scrivici per fissarla.', 'Before giving you the entry code we need to see you in a short video call, with your document in hand: the law requires it. Message us to arrange it.', 'Bevor Sie den Zugangscode erhalten, müssen wir Sie in einem kurzen Videoanruf mit dem Ausweis in der Hand sehen: So verlangt es das Gesetz. Schreiben Sie uns, um ihn zu vereinbaren.', 'Avant de vous donner le code d\'accès, nous devons vous voir lors d\'un court appel vidéo, pièce d\'identité en main : la loi l\'exige. Écrivez-nous pour le fixer.', 'Antes de darte el código de entrada tenemos que verte en una breve videollamada, con el documento en la mano: lo exige la ley. Escríbenos para concertarla.', 'Voordat je de toegangscode krijgt, moeten we je in een kort videogesprek zien, met je document in de hand: dat vereist de wet. Stuur ons een bericht om dit af te spreken.' ),
		'id_done'       => array( 'Fatto, grazie.', 'Done, thank you.', 'Erledigt, danke.', 'C\'est fait, merci.', 'Hecho, gracias.', 'Gedaan, bedankt.' ),
		'id_after'      => array( 'Si fa dopo i primi due passi.', 'Comes after the first two steps.', 'Folgt nach den ersten beiden Schritten.', 'Vient après les deux premières étapes.', 'Se hace después de los dos primeros pasos.', 'Volgt na de eerste twee stappen.' ),
		'guide'         => array( 'Apri la tua guida', 'Open your guide', 'Gästeführer öffnen', 'Ouvrir votre guide', 'Abrir tu guía', 'Open je gids' ),
		'e_required'    => array( 'Campo obbligatorio', 'Required', 'Pflichtfeld', 'Champ obligatoire', 'Campo obligatorio', 'Verplicht veld' ),
		'e_date'        => array( 'Data non valida', 'Invalid date', 'Ungültiges Datum', 'Date non valide', 'Fecha no válida', 'Ongeldige datum' ),
		'e_adult'       => array( 'L\'ospite principale deve essere maggiorenne', 'The main guest must be an adult', 'Der Hauptgast muss volljährig sein', 'Le voyageur principal doit être majeur', 'El huésped principal debe ser mayor de edad', 'De hoofdgast moet meerderjarig zijn' ),
		'e_prov'        => array( 'Due lettere, per esempio PI', 'Two letters, for example PI', 'Zwei Buchstaben, zum Beispiel PI', 'Deux lettres, par exemple PI', 'Dos letras, por ejemplo PI', 'Twee letters, bijvoorbeeld PI' ),
		'e_invalid'     => array( 'Controlla i campi segnati in rosso.', 'Please check the fields marked in red.', 'Bitte prüfen Sie die rot markierten Felder.', 'Vérifiez les champs marqués en rouge.', 'Revisa los campos marcados en rojo.', 'Controleer de rood gemarkeerde velden.' ),
		'e_slow'        => array( 'Troppi tentativi: riprova tra qualche minuto.', 'Too many attempts: try again in a few minutes.', 'Zu viele Versuche: Bitte in einigen Minuten erneut versuchen.', 'Trop de tentatives : réessayez dans quelques minutes.', 'Demasiados intentos: inténtalo en unos minutos.', 'Te veel pogingen: probeer het over een paar minuten opnieuw.' ),
		'e_pay'         => array( 'Il pagamento non si è aperto. Riprova o scrivici.', 'The payment page did not open. Try again or message us.', 'Die Zahlungsseite wurde nicht geöffnet. Versuchen Sie es erneut oder schreiben Sie uns.', 'La page de paiement ne s\'est pas ouverte. Réessayez ou écrivez-nous.', 'La página de pago no se abrió. Inténtalo de nuevo o escríbenos.', 'De betaalpagina ging niet open. Probeer het opnieuw of stuur ons een bericht.' ),
		'e_generic'     => array( 'Qualcosa non ha funzionato. Riprova o scrivici.', 'Something went wrong. Try again or message us.', 'Etwas hat nicht funktioniert. Versuchen Sie es erneut oder schreiben Sie uns.', 'Un problème est survenu. Réessayez ou écrivez-nous.', 'Algo no ha funcionado. Inténtalo de nuevo o escríbenos.', 'Er ging iets mis. Probeer het opnieuw of stuur ons een bericht.' ),
	);

	public static function get( string $k, string $lang ): string {
		$i = array_search( $lang, self::L, true );
		return self::T[ $k ][ false === $i ? 1 : $i ] ?? '';
	}

	/** @return array<string,string> */
	public static function all( string $lang ): array {
		$out = array();
		foreach ( self::T as $k => $_ ) {
			$out[ $k ] = self::get( $k, $lang );
		}
		return $out;
	}
}
