<?php
namespace CVM\Messages;

defined( 'ABSPATH' ) || exit;

/** Testi di partenza dei messaggi in tedesco, francese, spagnolo e olandese. Si modificano dalla pagina Messaggi. */
final class Translations {

	public const LANGS = array( 'de' => 'tedesco', 'fr' => 'francese', 'es' => 'spagnolo', 'nl' => 'olandese' );

	private const T = array(
		'confirm'   => array(
			'de' => "Hallo {name},\nvielen Dank für Ihre Buchung in {property}! Wir freuen uns, Sie vom {arrival} bis {departure} zu begrüßen.\n\nDer Check-in ist ab {checkin_time} Uhr, der Check-out bis {checkout_time} Uhr.\n\nBitte füllen Sie hier den Online-Check-in aus: Gäste anmelden und Kurtaxe bezahlen. Danach erhalten Sie den Gästeführer.\n{checkin_link}\n\nBei Fragen antworten Sie einfach hier.\nBis bald!",
			'fr' => "Bonjour {name},\nmerci d'avoir réservé {property} ! Nous vous attendons du {arrival} au {departure}.\n\nL'arrivée est possible à partir de {checkin_time}, le départ avant {checkout_time}.\n\nMerci de remplir ici l'enregistrement en ligne : inscrivez tous les voyageurs et payez la taxe de séjour. Vous recevrez ensuite le guide du logement.\n{checkin_link}\n\nPour toute question, répondez simplement ici.\nÀ bientôt !",
			'es' => "Hola {name},\n¡gracias por reservar {property}! Te esperamos del {arrival} al {departure}.\n\nLa entrada es a partir de las {checkin_time} y la salida antes de las {checkout_time}.\n\nPor favor, completa aquí el registro online: registra a todos los huéspedes y paga la tasa turística. Después recibirás la guía de la casa.\n{checkin_link}\n\nSi tienes alguna pregunta, responde aquí mismo.\n¡Hasta pronto!",
			'nl' => "Hallo {name},\nbedankt voor je boeking van {property}! We verwelkomen je graag van {arrival} tot {departure}.\n\nInchecken kan vanaf {checkin_time}, uitchecken vóór {checkout_time}.\n\nVul hier de online check-in in: registreer alle gasten en betaal de toeristenbelasting. Daarna ontvang je de gids van het huis.\n{checkin_link}\n\nHeb je vragen? Antwoord gewoon hier.\nTot snel!",
		),
		'info'      => array(
			'de' => "Hallo {name},\nalles ist in Ordnung, vielen Dank! Hier finden Sie alle Informationen für Ihren Aufenthalt vom {arrival} bis {departure}: Anfahrt, Zugangscode, WLAN und Hausregeln.\n{guide_link}\n\nDer Check-in ist ab {checkin_time} Uhr. Der Code der Schlüsselbox erscheint im Gästeführer ab {code_from}.\n\nBei Fragen antworten Sie einfach hier. Bis bald!",
			'fr' => "Bonjour {name},\ntout est en ordre, merci ! Voici toutes les informations pour votre séjour du {arrival} au {departure} : itinéraire, code d'accès, Wi-Fi et règles de la maison.\n{guide_link}\n\nL'arrivée est possible à partir de {checkin_time}. Le code de la boîte à clés apparaît dans le guide à partir du {code_from}.\n\nPour toute question, répondez simplement ici. À bientôt !",
			'es' => "Hola {name},\n¡todo está en orden, gracias! Aquí tienes toda la información para tu estancia del {arrival} al {departure}: cómo llegar, código de acceso, wifi y normas de la casa.\n{guide_link}\n\nLa entrada es a partir de las {checkin_time}. El código de la caja de llaves aparece en la guía desde el {code_from}.\n\nPara cualquier cosa, responde aquí mismo. ¡Hasta pronto!",
			'nl' => "Hallo {name},\nalles is in orde, bedankt! Hier vind je alle informatie voor je verblijf van {arrival} tot {departure}: route, toegangscode, wifi en huisregels.\n{guide_link}\n\nInchecken kan vanaf {checkin_time}. De code van het sleutelkastje verschijnt in de gids vanaf {code_from}.\n\nVragen? Antwoord gewoon hier. Tot snel!",
		),
		'documents' => array(
			'de' => "Hallo {name},\nbald beginnt Ihr Aufenthalt in {property}! Ihr Online-Check-in fehlt noch: Nach italienischem Recht müssen alle Gäste angemeldet werden.\n\nBitte tragen Sie hier die Daten jeder Person ein und bezahlen Sie die Kurtaxe. Es dauert nur wenige Minuten:\n{checkin_link}\n\nVielen Dank!",
			'fr' => "Bonjour {name},\nvotre séjour à {property} approche ! Il manque encore votre enregistrement en ligne : la loi italienne exige l'inscription de tous les voyageurs.\n\nIndiquez ici les données de chaque personne et payez la taxe de séjour, cela ne prend que quelques minutes :\n{checkin_link}\n\nMerci !",
			'es' => "Hola {name},\n¡falta poco para tu llegada a {property}! Todavía falta el registro online: la ley italiana exige registrar a todos los huéspedes.\n\nEscribe aquí los datos de cada persona y paga la tasa turística, solo lleva unos minutos:\n{checkin_link}\n\n¡Gracias!",
			'nl' => "Hallo {name},\nje verblijf in {property} komt eraan! Je online check-in ontbreekt nog: volgens de Italiaanse wet moeten alle gasten worden geregistreerd.\n\nVul hier de gegevens van elke persoon in en betaal de toeristenbelasting. Het duurt maar een paar minuten:\n{checkin_link}\n\nBedankt!",
		),
		'arrival'   => array(
			'de' => "Hallo {name},\nwir erwarten Sie am {arrival} ab {checkin_time} Uhr.\n\nAdresse: {address}\n\n{directions}\n\nWann werden Sie voraussichtlich ankommen?",
			'fr' => "Bonjour {name},\nnous vous attendons le {arrival} à partir de {checkin_time}.\n\nAdresse : {address}\n\n{directions}\n\nÀ quelle heure pensez-vous arriver ?",
			'es' => "Hola {name},\nte esperamos el {arrival} a partir de las {checkin_time}.\n\nDirección: {address}\n\n{directions}\n\n¿A qué hora piensas llegar?",
			'nl' => "Hallo {name},\nwe verwachten je op {arrival} vanaf {checkin_time}.\n\nAdres: {address}\n\n{directions}\n\nHoe laat denk je aan te komen?",
		),
		'guide'     => array(
			'de' => "Guten Morgen {name},\nheute ist es so weit! Hier ist der Gästeführer mit allem, was Sie brauchen, und unseren Tipps für Volterra:\n{guide_link}\n\nGute Reise!",
			'fr' => "Bonjour {name},\nc'est le grand jour ! Voici le guide du logement, avec tout ce qu'il vous faut et nos conseils sur Volterra :\n{guide_link}\n\nBon voyage !",
			'es' => "Buenos días {name},\n¡hoy es el día! Aquí tienes la guía de la casa, con todo lo necesario y nuestros consejos sobre Volterra:\n{guide_link}\n\n¡Buen viaje!",
			'nl' => "Goedemorgen {name},\nvandaag is het zover! Hier is de gids van het huis, met alles wat je nodig hebt en onze tips voor Volterra:\n{guide_link}\n\nGoede reis!",
		),
		'checkout'  => array(
			'de' => "Hallo {name},\nich hoffe, Sie genießen Ihren Aufenthalt. Zur Erinnerung: Der Check-out ist morgen bis {checkout_time} Uhr.\n\nVielen Dank und einen schönen Abend!",
			'fr' => "Bonjour {name},\nj'espère que votre séjour se passe bien. Petit rappel : le départ est demain avant {checkout_time}.\n\nMerci et bonne soirée !",
			'es' => "Hola {name},\nespero que estés disfrutando de la estancia. Te recuerdo que mañana la salida es antes de las {checkout_time}.\n\n¡Gracias y buenas noches!",
			'nl' => "Hallo {name},\nik hoop dat je een fijn verblijf hebt. Een kleine herinnering: morgen is het uitchecken vóór {checkout_time}.\n\nBedankt en een fijne avond!",
		),
		'thanks'    => array(
			'de' => "Hallo {name},\nvielen Dank für Ihren Aufenthalt in {property}! Wenn es Ihnen gefallen hat, hilft uns eine Bewertung sehr.\n\nWir hoffen, Sie wieder in Volterra zu sehen!",
			'fr' => "Bonjour {name},\nmerci d'avoir séjourné à {property} ! Si vous avez aimé, un avis nous aide beaucoup.\n\nNous espérons vous revoir à Volterra !",
			'es' => "Hola {name},\n¡gracias por alojarte en {property}! Si te ha gustado, una reseña nos ayuda mucho.\n\n¡Esperamos volver a verte en Volterra!",
			'nl' => "Hallo {name},\nbedankt voor je verblijf in {property}! Als het je beviel, helpt een beoordeling ons enorm.\n\nWe hopen je terug te zien in Volterra!",
		),
	);

	public static function get( string $key, string $lang ): string {
		return self::T[ $key ][ $lang ] ?? '';
	}
}
