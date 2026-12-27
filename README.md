# Casa Volterra Manager

Plugin WordPress che sostituisce Smoobu, PriceLabs e Vikey per Casa Volterra. Beds24 fa solo da collegamento certificato con Airbnb, Booking.com e Vrbo; tutto il resto vive qui.

Versione **0.10.0**: calendario, collegamento Beds24 con verifica guidata, iCal, import da Smoobu, API per Home Assistant, prenotazione diretta sul sito con Stripe, **prezzi dinamici, prezzi diversi per ogni portale e radar eventi con Claude**, messaggi, guida ospiti, **check-in online con tassa di soggiorno**. È un unico plugin a moduli: in *Casa Volterra → Moduli* ogni parte si accende e si spegne.

## Requisiti

- WordPress 6.5 o superiore, PHP 8.1 o superiore con l'estensione `sodium` (presente quasi ovunque).
- Un cron affidabile. WP-Cron parte solo quando qualcuno visita il sito: su un sito con poche visite conviene un cron vero che chiami `https://<sito>/wp-cron.php` ogni 5 minuti (dal pannello dell'hosting, oppure da Home Assistant con un `rest_command`).

## Installazione

1. Carica `casa-volterra-manager.zip` da *Plugin → Aggiungi nuovo → Carica plugin* e attivalo.
2. Si apre in **modalità simulazione**: prenotazioni e prezzi di prova, nessuna chiamata a Beds24. Serve per provare calendario, API e Home Assistant prima di aprire l'account.
3. Il menu **Casa Volterra** contiene: Calendario, Cruscotto, Prenotazioni, Prezzi, Prenotazione diretta, Collegamenti, Moduli, Impostazioni, Strumenti.

## Moduli

| Modulo | Cosa fa |
|---|---|
| Calendario e prenotazioni | Sempre attivo: calendario, elenco, cruscotto, registro, aggiornamenti |
| Collegamento Beds24 | Prenotazioni, prezzi, blocchi e messaggi da e verso i portali, con verifica guidata |
| Calendari iCal | Calendari dei portali in ingresso (riserva) e feed in uscita |
| Import da Smoobu | Storico delle prenotazioni prima di disdire Smoobu |
| Home Assistant | Stato della casa con token e notifiche via webhook |
| Prenotazione diretta | Motore di prenotazione sul sito con Stripe |
| Messaggi | Conversazioni dei portali, risposte, messaggi automatici da approvare o inviare da soli |
| Guida ospiti | Guida personale in sei lingue, a sezioni modificabili |
| Check-in | Dati degli ospiti, tassa di soggiorno con Stripe, foto del documento da accettare, registro della tassa |
| Polizia e Comune | Schedine ad Alloggiati Web, statistiche e imposta a Motourist, ricevute cifrate, archivio protetto da authenticator |
| Prezzi | Prezzi dinamici, un prezzo per ogni portale, festività, eventi, radar con Claude e apprendimento |

Spegnere un modulo non cancella dati né impostazioni: si nascondono le sue pagine, si fermano le sue attività automatiche e i suoi indirizzi API smettono di rispondere.

Consigliato: aggiungi in `wp-config.php` una chiave per la cifratura delle credenziali, così non dipende dai salt di WordPress:

```php
define( 'CVM_SECRET_KEY', 'una-stringa-lunga-e-casuale-di-almeno-40-caratteri' );
```

Va definita **prima** di inserire le credenziali; se la cambi dopo, vanno reinserite.

## Passaggio da Smoobu a Beds24

L'ordine consigliato, in bassa stagione:

1. **Storico**: in *Collegamenti → Smoobu* inserisci chiave API e segreto (Smoobu → Avanzate → Chiavi API), premi *Prova connessione*, copia l'ID dell'appartamento. In *Strumenti → Import storico da Smoobu* importa gli ultimi 2–3 anni.
2. **Beds24**: apri l'account (c'è una prova gratuita) e collega lì Airbnb, Booking.com e Vrbo. I portali accettano un solo channel manager alla volta: quando colleghi Beds24, Smoobu smette di gestirli.
3. **Codice invito**: in Beds24 genera un codice invito API con permessi di lettura e scrittura su `bookings`, `bookings-personal`, `inventory` e lettura su `properties`. Incollalo in *Collegamenti → Beds24* entro 15 minuti e premi *Collega*.
4. **Camera**: premi *Carica camere*, scegli l'appartamento e salva.
5. **Simulazione off**: disattiva la modalità simulazione. I dati di prova vengono cancellati e al primo giro arrivano le prenotazioni vere (senza notifiche a raffica).
6. **Webhook**: chiedi al supporto Beds24 di attivare i *booking webhooks* dell'API v2 verso l'indirizzo mostrato in *Collegamenti → Beds24*. Senza webhook le prenotazioni arrivano comunque, al controllo periodico (ogni 10 minuti, modificabile).
7. **Verifica**: in *Collegamenti → Beds24 → Verifica il collegamento* premi *Avvia la verifica* (con le prove di scrittura). Controlla permessi, camera, prenotazioni, dati degli ospiti, importi, portali riconosciuti, prezzi, scrittura dei prezzi, blocco date, messaggi, webhook, limite di chiamate e sincronizzazione. Disdici Smoobu solo con tutti i controlli verdi (o gialli che hai capito).
8. **Altri plugin**: le pulizie sono già in questo plugin (modulo Pulizie). TV Launcher e l'integrazione HACS di Smoobu vanno ricollegati all'API di questo plugin (vedi sotto) prima di disdire Smoobu.

## Calendario

- Vista **Mese** e **Agenda**; sul telefono parte l'agenda.
- Barre colorate per canale (colori ed etichette in *Collegamenti → Canali*), richieste tratteggiate, blocchi rigati, cancellate su richiesta.
- In ogni giorno: prezzo e soggiorno minimo letti da Beds24, ed eventuali eventi.
- **Selezione**: trascina sui giorni, oppure tocca la prima e l'ultima notte. Si apre una finestra per impostare prezzo e soggiorno minimo, o per bloccare le date. Con Beds24 collegato i valori partono anche verso i portali.
- Il ruolo **Casa Volterra · Staff** (per chi fa le pulizie) vede solo il calendario, senza email, telefoni e importi.

## Prezzi

Pagina *Casa Volterra → Prezzi*, con quattro schede.

**Come si forma il prezzo di una notte**

`prezzo = base di stagione × giorno della settimana × evento × ritmo di prenotazione × anticipo × notti isolate × mercato`

poi il risultato viene tenuto tra minimo e massimo della stagione (nei giorni di evento il tetto sale al *massimo nei giorni di evento*), non si sposta più del *passo massimo* (±20% di default) dal prezzo attuale, viene arrotondato (all'euro, ai 5 euro o a finale 9) senza scavalcare quei limiti, e non scende mai sotto il *minimo assoluto*. L'IA non decide mai un prezzo: lo calcola questa formula, con i tuoi limiti.

- **Regole**: prezzo base e limiti, stagioni (anche a cavallo dell'anno, es. 20/12–06/01), giorni della settimana, last minute che cresce piano piano, date lontane, ritmo di prenotazione (se intorno è pieno sale, se è vuoto e mancano poche settimane scende), notti isolate tra due prenotazioni (sconto e soggiorno minimo pari al buco), festività italiane con Pasqua calcolata.
- **Modalità**: *Propone* (calcola ogni notte, tu scegli cosa applicare), *Automatico* (applica da solo, sempre entro i limiti; email di riepilogo facoltativa), *Spento*. Si ricalcola ogni notte e un minuto dopo ogni prenotazione nuova, modificata o cancellata.
- **Proposte**: grafico dei prossimi 12 mesi (attuale e proposto, eventi in giallo), poi mese per mese ogni notte con prezzo attuale, proposto, soggiorno minimo, i motivi ("Sabato +15%", "Notti isolate −15%", "Passo massimo…") e i prezzi che andrebbero sui portali. Applichi tutto, solo i giorni spuntati, o senza il limite di variazione. Le notti prenotate non si toccano.
- **Blocco**: un prezzo messo a mano dal calendario resta bloccato (🔒) e il pricing non lo cambia finché non lo sblocchi (dal calendario o dalle proposte). Nella finestra del calendario puoi togliere la spunta "Blocca il prezzo".

**Un prezzo per ogni portale** (scheda *Portali*)

Per Airbnb, Booking.com, Vrbo ed Expedia: prezzo dedicato sì/no, ricarico %, *copri la commissione* (divide per 1 − commissione), ritocco fisso €/notte, minimo e massimo del portale. I prezzi dei portali si arrotondano sempre per eccesso, così il ricarico non si perde. La tabella mostra subito l'esempio con base 100 €, c'è una prova con il prezzo che vuoi e l'elenco dei prossimi 14 giorni.

Come arriva ai portali: Beds24 ha fino a 16 *prezzi giornalieri* (Daily Prices). Il prezzo base va nel prezzo giornaliero indicato in *Collegamenti → Beds24* (di solito 1); ogni portale con prezzo dedicato ne usa un altro (2, 3, 4…). In Beds24, una volta sola:

1. *Prezzi → Prezzi giornalieri*: attiva tanti prezzi giornalieri quanti portali con prezzo dedicato.
2. Per ognuno spunta solo il canale a cui è destinato (1 per il sito Beds24 e i portali senza prezzo dedicato).
3. Nelle impostazioni di ogni canale togli eventuali moltiplicatori di prezzo, altrimenti il ricarico si applica due volte.
4. Qui premi *Reinvia i prezzi*, poi *Verifica il collegamento*: il controllo "Prezzi dei portali" dice se ogni prezzo giornaliero arriva pieno.

Quando cambi le regole dei portali, il plugin rimanda da solo i giorni interessati (e solo quelli).

**Eventi e radar** (scheda *Eventi e radar*)

- Eventi inseriti a mano (subito confermati) o trovati dal radar (da approvare). Ogni evento ha categoria, aumento %, soggiorno minimo, pubblico, distanza, fonte e storia delle modifiche. Il giorno prima e dopo vale metà (*giorni di salita e discesa*).
- **Radar con Claude**: incolla la chiave API di Anthropic (console.anthropic.com → API Keys; imposta lì anche un tetto di spesa). Ogni settimana (o ogni 2 settimane, o ogni mese) Claude cerca sul web gli eventi entro il raggio scelto da Volterra, verifica quelli della lista *Eventi da tenere d'occhio* (Bocelli a Lajatico, AD 1398, Volterragusto…) e li mette tra quelli da approvare con date, fonte e affidabilità. Se un evento già noto cambia date, lo aggiorna e lo scrive nella storia; quelli scartati non tornano. L'aumento lo calcola la formula: categoria × pubblico × distanza.
- *Approva da solo gli eventi sicuri*: solo con fonte e affidabilità almeno 80%.
- Costi: ogni ricerca web costa 1 centesimo di dollaro più i token; con 8 ricerche a settimana sono pochi dollari l'anno. In pagina vedi il consumo del mese e c'è un tetto di scansioni mensili.
- **Apprendimento**: dopo ogni evento il plugin misura il ricavo per notte disponibile nelle notti dell'evento contro le 4 settimane intorno, e corregge la stima (di default 70% vecchia, 30% osservata). Gli eventi che si ripetono vengono riproposti l'anno dopo con la stima corretta. Con almeno 2 eventi misurati, anche l'aumento della categoria tiene conto di quanto osservato.

## Messaggi

*Casa Volterra → Messaggi*: conversazioni, coda "Da inviare", messaggi automatici. Il percorso è uno solo, nei due sensi: portale, Beds24, plugin. Quando un ospite scrive, il webhook di Beds24 avvisa il sito, che legge subito quella conversazione nella stessa richiesta e manda la notifica; ogni 5 minuti un giro di controllo rilegge tutto, nel caso un avviso si perda. La scheda *Portali* dice per ogni portale se i messaggi passano di qui: da un portale collegato a Beds24 solo con il calendario (iCal) passano le date, non i messaggi. Gli automatismi si accendono da *Messaggi automatici → Prepara i messaggi automatici*, dopo aver spento quelli di Smoobu e MyVikey. "Esito incerto" vuol dire che la connessione è caduta durante l'invio: controlla sul portale prima di rimandare. Test: `php tests/messages.php /percorso/di/wp-load.php`, 37 controlli con un Beds24 finto.

## App per il telefono

Casa Volterra → App per il telefono: si inquadra il codice QR, si aggiunge alla schermata Home e si accettano le notifiche. Nessun servizio intermedio: il plugin firma (VAPID) e cifra ogni notifica. Su iPhone serve iOS 16.4.

## Prenotazione diretta

Il sito vende le date direttamente, senza commissioni: calendario con prezzi, ospiti, extra, codice sconto, riepilogo, dati dell'ospite e pagamento su Stripe.

**Come funziona**

1. L'ospite sceglie le date. Il prezzo di ogni notte è il prezzo base di Beds24 (lo stesso del calendario) meno lo sconto diretto (5% predefinito); il soggiorno minimo arriva anche lui da Beds24.
2. Quando preme *Prenota e paga*, il plugin rilegge da Beds24 disponibilità e prezzi in tempo reale, crea la prenotazione **in pagamento** e blocca subito le date in Beds24, così i portali non le vendono nel frattempo.
3. L'ospite paga su Stripe (carte, Apple Pay, Google Pay e gli altri metodi attivi sul tuo account). Al ritorno, o appena arriva il webhook, la prenotazione è **confermata**: in Beds24 il blocco diventa la prenotazione con i dati dell'ospite, partono l'email all'ospite e l'avviso a te.
4. Se non paga entro il tempo (30 minuti) o torna indietro, le date si liberano da sole, anche in Beds24.
5. Con **acconto e saldo** la carta resta salvata su Stripe e il saldo si addebita da solo N giorni prima dell'arrivo. Se la banca lo rifiuta, l'ospite riceve un'email con il link per pagare e tu un avviso; il plugin riprova per altri 2 giorni.
6. **Cauzione** (facoltativa): il giorno prima dell'arrivo viene bloccata sulla carta senza addebito e liberata dopo la partenza. Dalla scheda puoi trattenerne una parte. Una pre-autorizzazione dura circa 7 giorni.
7. **Cancellazione**: dalla scheda della prenotazione scegli quanto rimborsare (il plugin propone l'importo secondo le tue regole). Se lo permetti, l'ospite può cancellare da solo dalla pagina *La tua prenotazione*.

**Impostazione**

1. *Prenotazione diretta → Pagamento*: incolla la chiave segreta di **test** di Stripe (`sk_test_…`) e premi *Prova la chiave*.
2. Su Stripe, *Sviluppatori → Webhook → Aggiungi endpoint*: indirizzo `https://<sito>/wp-json/cvm/v1/stripe/webhook`, eventi `checkout.session.completed`, `checkout.session.expired`, `checkout.session.async_payment_succeeded`, `checkout.session.async_payment_failed`, `payment_intent.succeeded`, `payment_intent.payment_failed`, `payment_intent.canceled`, `charge.refunded`. Copia il segreto di firma (`whsec_…`) nel plugin.
3. Crea una pagina **Prenota** con il blocco *Prenotazione Casa Volterra* (o lo shortcode `[cvm_booking]`) e una pagina **La tua prenotazione** con `[cvm_booking_manage]`; sceglile in *Condizioni e campi*, insieme alle pagine delle condizioni e della privacy.
4. Regole, prezzi, extra, codici sconto, aspetto, testi (italiano e inglese) ed email si impostano nelle altre schede. Le email partono con la funzione email di WordPress: usa un plugin SMTP e un indirizzo del tuo dominio.
5. Prova tutto con le carte di test di Stripe (`4242 4242 4242 4242`, `4000 0000 0000 9995` per un rifiuto), poi passa la modalità su **Reale** e inserisci chiave e webhook reali.

**Mostrare il modulo**

- `[cvm_booking]` modulo completo · `[cvm_calendar]` solo disponibilità · `[cvm_search]` barra date e ospiti per la home · `[cvm_booking_manage]` pagina dell'ospite. Opzioni: `lang="it|en"`, `months="1|2|3"`, `layout="horizontal|vertical|compact"`, `title="no"`.
- Blocco Gutenberg *Prenotazione Casa Volterra*, con le stesse opzioni e l'allineamento largo o pieno.
- Su un altro sito: *Incorpora nel sito* genera il codice `<iframe>` che adatta da solo l'altezza. Il dominio va aggiunto tra i *Siti che possono incorporare l'iframe*.
- La lingua segue il browser del visitatore (italiano, altrimenti inglese); con Polylang o WPML scegli *Come la lingua del sito*.

## Home Assistant

- **Lettura** (sempre disponibile): `GET https://<sito>/wp-json/cvm/v1/status` con header `Authorization: Bearer <token>`. Il token è in *Collegamenti → Home Assistant*. Da lì scarichi anche il pacchetto YAML pronto (sensori + automazioni di esempio).
- **Notifiche**: se Home Assistant è raggiungibile da internet, imposta l'URL del webhook (`https://<ha>/api/webhook/casa_volterra`) e scegli gli eventi: nuova, modificata, cancellata, arrivo oggi, partenza oggi.
- Se l'hosting toglie l'header `Authorization` (succede con alcuni Apache in FastCGI), usa al suo posto `X-CVM-Token: <token>`.
- Altri endpoint con lo stesso token: `GET /wp-json/cvm/v1/bookings?from=AAAA-MM-GG&to=AAAA-MM-GG`.

Esempio di risposta di `/status`:

```json
{
  "occupied": true,
  "guests": 3,
  "current": { "first_name": "Emma", "lang": "de", "arrival": "2027-07-21", "departure": "2027-07-25", "channel_name": "Airbnb" },
  "next": { "arrival": "2027-07-27" },
  "arrivals": { "today": [], "tomorrow": [] },
  "departures": { "today": [], "tomorrow": [] },
  "checkin_time": "15:00",
  "checkout_time": "10:00"
}
```

## Aggiornamenti da GitHub

L'intestazione `Update URI` punta a `github.com/risik01/casa-volterra-manager`. Il plugin controlla l'ultima release e la propone in *Bacheca → Aggiornamenti*, senza caricare zip a mano. Il repository si cambia in *Impostazioni → Generale*.

Per pubblicare una versione:

1. Aggiorna la versione in `casa-volterra-manager.php` (intestazione `Version` e costante `CVM_VERSION`) e in `CHANGELOG.md`.
2. Fai il push su `main`. La GitHub Action `release.yml` vede la versione nuova, controlla la sintassi, esegue i test JavaScript, crea `casa-volterra-manager.zip` e pubblica la release `vX.Y.Z` con lo zip allegato. Funziona anche con un tag `vX.Y.Z` o a mano da *Actions → Release → Run workflow*.

Lo zip dell'ultima versione si scarica sempre da:
`https://github.com/risik01/casa-volterra-manager/releases/latest/download/casa-volterra-manager.zip`

## Test

- `node tests/calendar-layout.test.js` — calcoli del calendario.
- `php tests/integration.php /percorso/di/wp-load.php` — 118 controlli su un WordPress di **prova** (scrive nel database): attivazione, impostazioni, cifratura, iCal, firma Smoobu, client Beds24 con risposte simulate, sincronizzazione, API, schermate.
- `php tests/direct.php /percorso/di/wp-load.php` — 122 controlli sulla prenotazione diretta con uno Stripe finto: disponibilità, preventivo, prenotazione, blocco in Beds24, webhook firmato, conferma, scadenza, pagamento in ritardo, saldo, carta rifiutata, cauzione, rimborsi, cancellazioni, email, shortcode, blocco, verifica Beds24, moduli, schermate. Va lanciato dopo `integration.php`.
- `php tests/pricing.php /percorso/di/wp-load.php` — 75 controlli sui prezzi con un Claude finto: prezzi dei portali e arrotondamenti, invio a Beds24 dei prezzi giornalieri, blocchi, riallineamento, Pasqua e festività, stagioni, ogni fattore della formula, limiti, modalità, eventi, radar (ricerca in pausa, doppioni, date cambiate, scartati, approvazione automatica, tetto mensile, consumi), apprendimento, verifica Beds24, schermate. Va lanciato dopo `direct.php`.

- `php tests/guide.php /percorso/di/wp-load.php` — 37 controlli sulla guida con un Claude finto. Va lanciato dopo `integration.php`.
- `php tests/checkin.php /percorso/di/wp-load.php` — 58 controlli sul check-in con uno Stripe finto. Va lanciato dopo `integration.php`.
- `php tests/police.php /percorso/di/wp-load.php` — 60 controlli su archivio protetto, Alloggiati Web, Motourist, ricevute e pagina Ospiti con portali finti. Va lanciato dopo `integration.php`.

## Cosa è stato verificato e cosa no

- Verificato: tutto il flusso in simulazione, le pagine dei prezzi in un browser vero (applicare giorni scelti, bloccare, esempi dei portali mentre scrivi, approvare e aggiungere eventi, lucchetto nel calendario), la firma HMAC di Smoobu (identica a `openssl`), il protocollo di autenticazione Beds24 (codice invito, rinnovo, nuovo tentativo dopo 401) con risposte simulate, la prenotazione diretta dall'inizio alla fine in un browser vero (scelta date, extra, codice, dati, pagamento con uno Stripe finto, ritorno, date occupate, pagamento annullato, telefono, iframe in inglese).
- Da verificare con Stripe vero, in modalità test: il pagamento reale, il webhook e l'addebito del saldo con la carta salvata. Il codice segue l'API documentata di Stripe (Checkout Sessions, PaymentIntents fuori sessione, cattura manuale, rimborsi, firma dei webhook).
- Da verificare con la tua chiave Anthropic: la prima scansione vera del radar (premi *Prova la chiave*, poi *Cerca ora* e controlla gli eventi proposti). Il codice segue l'API documentata (Messages con lo strumento di ricerca web).
- Da verificare al primo collegamento vero: che Beds24 accetti i prezzi giornalieri 2–5 per i portali come configurato da te, i nomi esatti di alcuni campi delle prenotazioni Beds24 (il codice ne legge più varianti) e la forma del payload dei webhook. In caso di dubbi il registro in *Strumenti* mostra ogni chiamata.
