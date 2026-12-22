<?php
namespace CVM\Checkin;

defined( 'ABSPATH' ) || exit;

/** Testi della pagina di check-in. Colonne: it, en, de, fr, es, nl. */
final class Texts {

	private const L = array( 'it', 'en', 'de', 'fr', 'es', 'nl' );
	private const T = array(
		'step4'         => array( 'La nostra verifica', 'Our check', 'Unsere Prüfung', 'Notre vérification', 'Nuestra comprobación', 'Onze controle' ),
		'review_wait'   => array( 'Hai finito, grazie! Controlliamo i documenti e ti mandiamo un messaggio con tutte le informazioni. Non devi fare altro.', 'You are done, thank you! We will check the documents and send you a message with all the information. There is nothing else to do.', 'Fertig, vielen Dank! Wir prüfen die Ausweise und senden Ihnen eine Nachricht mit allen Informationen. Sie müssen nichts weiter tun.', 'C\'est terminé, merci ! Nous vérifions les documents et vous envoyons un message avec toutes les informations. Vous n\'avez rien d\'autre à faire.', '¡Has terminado, gracias! Comprobamos los documentos y te enviamos un mensaje con toda la información. No tienes que hacer nada más.', 'Je bent klaar, bedankt! We controleren de documenten en sturen je een bericht met alle informatie. Je hoeft verder niets te doen.' ),
		'review_ok'     => array( 'Tutto a posto: trovi le informazioni nella guida.', 'All set: you will find the information in your guide.', 'Alles in Ordnung: Die Informationen finden Sie im Gästeführer.', 'Tout est en ordre : les informations se trouvent dans votre guide.', 'Todo en orden: encontrarás la información en la guía.', 'Alles in orde: je vindt de informatie in je gids.' ),
		'step3'         => array( 'Documento', 'ID document', 'Ausweis', 'Pièce d\'identité', 'Documento', 'Identiteitsbewijs' ),
		'after'         => array( 'Si fa dopo i passi precedenti.', 'Comes after the previous steps.', 'Folgt nach den vorherigen Schritten.', 'Vient après les étapes précédentes.', 'Se hace después de los pasos anteriores.', 'Volgt na de vorige stappen.' ),
		'doc_intro'     => array( 'Fotografa il documento originale dell\'ospite principale. Non una fotocopia, né lo schermo di un telefono.', 'Take a photo of the main guest\'s original document. Not a photocopy, and not a phone screen.', 'Fotografieren Sie den Originalausweis des Hauptgastes. Keine Kopie und keinen Handybildschirm.', 'Photographiez la pièce d\'identité originale du voyageur principal. Ni photocopie, ni écran de téléphone.', 'Fotografía el documento original del huésped principal. Ni una fotocopia ni la pantalla de un teléfono.', 'Maak een foto van het originele document van de hoofdgast. Geen kopie en geen telefoonscherm.' ),
		'doc_tips'      => array( 'Tutto il documento nell\'inquadratura, buona luce, niente riflessi.', 'The whole document in the frame, good light, no glare.', 'Ganzer Ausweis im Bild, gutes Licht, keine Spiegelungen.', 'Document entier dans le cadre, bonne lumière, sans reflets.', 'Todo el documento en el encuadre, buena luz, sin reflejos.', 'Het hele document in beeld, goed licht, geen weerspiegeling.' ),
		'front'         => array( 'Fronte', 'Front', 'Vorderseite', 'Recto', 'Anverso', 'Voorkant' ),
		'back'          => array( 'Retro', 'Back', 'Rückseite', 'Verso', 'Reverso', 'Achterkant' ),
		'photo_page'    => array( 'Pagina con la foto', 'Photo page', 'Seite mit dem Foto', 'Page avec la photo', 'Página con la foto', 'Pagina met de foto' ),
		'take'          => array( 'Scatta la foto', 'Take the photo', 'Foto aufnehmen', 'Prendre la photo', 'Hacer la foto', 'Foto maken' ),
		'retake'        => array( 'Rifai la foto', 'Take it again', 'Neu aufnehmen', 'Reprendre la photo', 'Repetir la foto', 'Opnieuw maken' ),
		'doc_send'      => array( 'Invia le foto', 'Send the photos', 'Fotos senden', 'Envoyer les photos', 'Enviar las fotos', 'Foto\'s versturen' ),
		'doc_privacy'   => array( 'Le foto sono cifrate e vengono cancellate appena la registrazione è conclusa.', 'The photos are encrypted and deleted as soon as the registration is complete.', 'Die Fotos werden verschlüsselt und nach Abschluss der Anmeldung gelöscht.', 'Les photos sont chiffrées et supprimées dès que l\'enregistrement est terminé.', 'Las fotos se cifran y se eliminan en cuanto termina el registro.', 'De foto\'s worden versleuteld en verwijderd zodra de registratie klaar is.' ),
		'doc_done'      => array( 'Documento ricevuto, grazie.', 'Document received, thank you.', 'Ausweis erhalten, danke.', 'Pièce d\'identité reçue, merci.', 'Documento recibido, gracias.', 'Document ontvangen, bedankt.' ),
		'doc_redo'      => array( 'Le foto non vanno bene: per favore rifalle con il documento originale.', 'The photos are not usable: please take them again with the original document.', 'Die Fotos sind nicht brauchbar: Bitte nehmen Sie sie mit dem Originalausweis neu auf.', 'Les photos ne conviennent pas : merci de les refaire avec le document original.', 'Las fotos no sirven: repítelas con el documento original, por favor.', 'De foto\'s zijn niet bruikbaar: maak ze opnieuw met het originele document.' ),
		'doc_stripe'    => array( 'La verifica si fa sulla pagina sicura di Stripe, con la fotocamera del telefono.', 'The check takes place on Stripe\'s secure page, using your phone camera.', 'Die Prüfung erfolgt auf der sicheren Seite von Stripe mit der Handykamera.', 'La vérification se fait sur la page sécurisée de Stripe, avec l\'appareil photo du téléphone.', 'La verificación se hace en la página segura de Stripe, con la cámara del teléfono.', 'De controle gebeurt op de beveiligde pagina van Stripe, met de camera van je telefoon.' ),
		'doc_start'     => array( 'Verifica il documento', 'Verify the document', 'Ausweis prüfen', 'Vérifier le document', 'Verificar el documento', 'Document controleren' ),
		'doc_wait'      => array( 'Stiamo controllando il documento: bastano pochi minuti.', 'We are checking the document: it only takes a few minutes.', 'Der Ausweis wird geprüft: Das dauert nur wenige Minuten.', 'Nous vérifions le document : cela ne prend que quelques minutes.', 'Estamos comprobando el documento: solo tarda unos minutos.', 'We controleren het document: dit duurt maar een paar minuten.' ),
		'doc_fail'      => array( 'La verifica non è riuscita. Riprova con il documento originale, oppure scrivici.', 'The check did not succeed. Try again with the original document, or message us.', 'Die Prüfung ist fehlgeschlagen. Versuchen Sie es mit dem Originalausweis erneut oder schreiben Sie uns.', 'La vérification a échoué. Réessayez avec le document original ou écrivez-nous.', 'La verificación no ha funcionado. Inténtalo de nuevo con el documento original o escríbenos.', 'De controle is niet gelukt. Probeer het opnieuw met het originele document, of stuur ons een bericht.' ),
		'e_blur'        => array( 'La foto è mossa o sfocata: riprova.', 'The photo is blurry: try again.', 'Das Foto ist unscharf: bitte erneut versuchen.', 'La photo est floue : réessayez.', 'La foto está borrosa: inténtalo de nuevo.', 'De foto is onscherp: probeer het opnieuw.' ),
		'e_dark'        => array( 'La foto è troppo scura: serve più luce.', 'The photo is too dark: more light is needed.', 'Das Foto ist zu dunkel: Es braucht mehr Licht.', 'La photo est trop sombre : il faut plus de lumière.', 'La foto está demasiado oscura: hace falta más luz.', 'De foto is te donker: er is meer licht nodig.' ),
		'e_glare'       => array( 'C\'è troppo riflesso: inclina un po\' il documento.', 'There is too much glare: tilt the document slightly.', 'Zu starke Spiegelung: Neigen Sie den Ausweis leicht.', 'Il y a trop de reflets : inclinez un peu le document.', 'Hay demasiado reflejo: inclina un poco el documento.', 'Te veel weerspiegeling: kantel het document iets.' ),
		'e_small'       => array( 'La foto è troppo piccola: avvicinati al documento.', 'The photo is too small: move closer to the document.', 'Das Foto ist zu klein: Gehen Sie näher heran.', 'La photo est trop petite : rapprochez-vous du document.', 'La foto es demasiado pequeña: acércate al documento.', 'De foto is te klein: ga dichter bij het document.' ),
		'e_photo'       => array( 'Non riesco a leggere questa immagine: scatta una nuova foto.', 'This image cannot be read: take a new photo.', 'Dieses Bild kann nicht gelesen werden: Nehmen Sie ein neues Foto auf.', 'Cette image est illisible : prenez une nouvelle photo.', 'No se puede leer esta imagen: haz una foto nueva.', 'Deze afbeelding is niet leesbaar: maak een nieuwe foto.' ),
		'e_same'        => array( 'Fronte e retro sono la stessa foto.', 'Front and back are the same photo.', 'Vorder- und Rückseite sind dasselbe Foto.', 'Le recto et le verso sont la même photo.', 'El anverso y el reverso son la misma foto.', 'Voor- en achterkant zijn dezelfde foto.' ),
		'title'         => array( 'Check-in online', 'Online check-in', 'Online-Check-in', 'Enregistrement en ligne', 'Registro online', 'Online inchecken' ),
		'intro'         => array( 'La legge italiana chiede di registrare ogni persona che dorme in casa. Bastano pochi minuti: tieni a portata di mano i documenti.', 'Italian law requires every person staying in the house to be registered. It only takes a few minutes: keep your ID documents at hand.', 'Nach italienischem Recht muss jede übernachtende Person angemeldet werden. Es dauert nur wenige Minuten: Halten Sie die Ausweise bereit.', 'La loi italienne exige l\'enregistrement de chaque personne qui dort dans le logement. Quelques minutes suffisent : gardez vos pièces d\'identité à portée de main.', 'La ley italiana exige registrar a cada persona que duerme en la casa. Solo lleva unos minutos: ten a mano los documentos.', 'Volgens de Italiaanse wet moet iedereen die in het huis slaapt worden geregistreerd. Het duurt maar een paar minuten: houd de identiteitsbewijzen bij de hand.' ),
		'step1'         => array( 'Ospiti', 'Guests', 'Gäste', 'Voyageurs', 'Huéspedes', 'Gasten' ),
		'step2'         => array( 'Tassa di soggiorno', 'Tourist tax', 'Kurtaxe', 'Taxe de séjour', 'Tasa turística', 'Toeristenbelasting' ),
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
		'confirm'       => array( 'Confermo che i dati sono corretti. Servono per gli obblighi di legge verso la Polizia di Stato e il Comune e sono conservati cifrati.', 'I confirm that the details are correct. They are needed for legal obligations towards the State Police and the Municipality and are stored encrypted.', 'Ich bestätige, dass die Angaben richtig sind. Sie sind für die gesetzlichen Meldepflichten gegenüber Polizei und Gemeinde nötig und werden verschlüsselt gespeichert.', 'Je confirme que les données sont exactes. Elles sont nécessaires aux obligations légales envers la Police d\'État et la commune et conservées chiffrées.', 'Confirmo que los datos son correctos. Son necesarios para las obligaciones legales con la Policía y el Ayuntamiento y se guardan cifrados.', 'Ik bevestig dat de gegevens kloppen. Ze zijn nodig voor wettelijke verplichtingen tegenover de politie en de gemeente en worden versleuteld bewaard.' ),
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
		return self::T[ $k ][ false === $i ? 1 : $i ] ?? '';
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
