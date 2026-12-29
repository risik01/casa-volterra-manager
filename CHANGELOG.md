# Changelog

## 1.4.2
- Messaggi: quando Beds24 manda per la prima volta tutta la conversazione di una prenotazione, i messaggi vecchi dell'ospite entrano in archivio già letti e non fanno più partire avvisi. Vale per quelli scritti da più di tre giorni, e per quelli di più di due ore a cui hai già risposto. Un messaggio appena scritto avvisa come prima.
- App, Statistiche: i mesi sono in ordine dal più recente al più vecchio e ognuno porta il suo anno. I mesi futuri ancora senza arrivi non si elencano. Anche «Tutti gli anni» parte dal più recente.

## 1.4.1
- Recensioni: si rileggono da Beds24 ogni ora (prima una volta al giorno, alle 7) e quando ne arriva una nuova parte l'avviso sul telefono, con voto e ospite. L'avviso si sceglie tra gli altri in App per il telefono; chi ha già l'app lo trova acceso.
- Recensioni: quelle degli ultimi due mesi si chiedono sempre a parte. Beds24 ne restituisce al massimo 100 per volta a partire dalla data chiesta, e con uno storico lungo le più recenti potevano restare fuori.
- Recensioni: valgono per l'alloggio, non per la singola prenotazione, quindi arrivano anche quelle di chi ha soggiornato prima del collegamento con Beds24.

## 1.4.0
- Anticipo minimo anche sui portali: nei giorni in cui non si può più arrivare (oggi, con un giorno di anticipo) il plugin chiude l'arrivo sul calendario di Beds24, che lo passa a Booking e Airbnb. Lo fa a mezzanotte e lo ricontrolla ogni sei ore; non tocca prezzi, notti minime né i blocchi messi a mano su Beds24. Si spegne da Prenotazione diretta → Soggiorno.
- Notti isolate: il soggiorno minimo scende alla lunghezza del buco ma mai sotto il soggiorno minimo generale. Con minimo 2, due notti libere in una stagione da 3 si vendono a 2; una notte singola resta a 2 e non viene più mandata ai portali con minimo 1.

## 1.3.9
- Prezzi in automatico: quando cambi le regole dei prezzi, quelli nuovi vengono applicati subito. Prima venivano solo preparati e restavano fermi fino al ricalcolo del mattino.

## 1.3.8
- Prezzi in automatico: l'app non dice più che delle notti "aspettano il tuo sì" quando non serve nessuna approvazione. Dice quante notti sta per aggiornare da solo.
- Prezzi in automatico: se un prezzo non è più quello consigliato (per esempio dopo la rilettura da Beds24) torna a posto da solo entro un'ora, senza aspettare il ricalcolo del mattino.
- Registro: quando Beds24 restituisce un prezzo o un soggiorno minimo diverso da quello che gli era stato mandato viene scritto, con un giorno di esempio.

## 1.3.7
- Notifiche su iPhone (da iOS 18.4): l'iscrizione si fa al telefono stesso e non più all'app, così la notifica compare senza che il telefono debba svegliare l'app. Alla prima apertura l'app passa da sola all'iscrizione nuova, al primo tocco.

## 1.3.6
- Notifiche su iPhone: partono nella forma che iPhone (da iOS 18.4) mostra da solo, senza dover svegliare l'app. Era il punto in cui si perdevano: il servizio di Apple le accettava e sul telefono non compariva niente. Gli altri telefoni continuano a riceverle come prima.
- Prova delle notifiche: se il telefono non conferma, l'app chiede se la notifica è comparsa; se no, ne fa comparire una dal telefono stesso per capire dove si ferma, e i dati della prova restano sul sito (App per il telefono → Telefoni collegati), insieme a cosa ha risposto il servizio di notifiche all'ultimo invio.
- Avvisi di Beds24: dove il server non sa chiudere la risposta prima di lavorare, nella richiesta di Beds24 si leggono solo il messaggio e si manda la notifica; il resto (prenotazioni, messaggi automatici, assistente) parte in una richiesta a parte, così Beds24 non resta ad aspettare.

## 1.3.5
- Messaggi dei portali: ogni avviso di Beds24 viene trattato nella stessa richiesta, senza aspettare il giro pianificato. Si legge subito la conversazione di quella prenotazione, parte la notifica sul telefono, poi prenotazioni, messaggi automatici e assistente. Più avvisi vicini diventano un lavoro solo; se Beds24 non risponde l'avviso resta in attesa e lo riprende il giro di controllo.
- Messaggi nei due sensi: una risposta scritta dall'app del portale compare anche qui, e la bozza che l'assistente aveva preparato decade.
- Aprendo i messaggi, dal sito o dall'app, parte una rilettura dietro le quinte (al massimo una al minuto).
- Nuova scheda Messaggi → Portali: per ogni portale dice se i messaggi passano di qui, quando è arrivato l'ultimo, l'ultimo avviso di Beds24 e quali prenotazioni restano fuori.
- Portale collegato solo con il calendario (iCal): da lì i messaggi non passano. Ora viene detto in chiaro, non si prova più a inviare a vuoto e il cruscotto ricorda che il link del check-in va mandato a mano.
- Notifiche: se un telefono smette di confermarle arriva un'email, una volta sola.
- Assistente: un messaggio arrivato mentre sta lavorando non si perde più.
- Polizia: niente più promemoria "schedina da inviare" per chi ha fatto il check-in con un altro servizio.

## 1.3.4
- App: nel messaggio per le pulizie si scelgono i mesi, uno o più; tolta la riga con il giorno della pulizia.

## 1.3.3
- App: prezzo pagato, rimborsabile o no (e fino a quando) e sconto Genius in cima alla scheda, negli elenchi e nel calendario.

## 1.3.2
- App: l'invito al check-in risulta mandato anche quando il link è stato scritto a mano.

## 1.3.0
- App: centro di controllo. Scheda ospite con tutti i passi (check-in, documenti, tassa, Polizia, Comune) e a chi tocca, importi, chi è, note modificabili.
- App: statistiche con grafico a torta per portale; messaggio con le prenotazioni per chi pulisce, da copiare o mandare; elenco degli avvisi già mandati.
- App: scegli i pulsanti in basso e le sezioni da vedere.
- Prezzi: dall'app si decide se cambiano da soli o dopo la tua approvazione, anche solo oltre una certa variazione.
- Notifiche: il telefono conferma la ricezione; se iPhone cancella l'iscrizione l'app se ne accorge e si ricollega. Nuovi avvisi per check-in compilato, tassa pagata, invii riusciti, ospiti in ritardo e prezzi.

## 1.2.1
- Un soggiorno passato che Smoobu dà ancora confermato si può segnare come cancellato dalla sua scheda. I dati restano.
- Controllo sito: dopo ogni aggiornamento ricontrolla da solo pagine ed errori, così non restano avvisi già risolti.

## 1.2.0
- Statistiche: chi ha usato lo sconto Genius e quanto è costato, chi ha scelto la cancellazione gratuita e chi la tariffa non rimborsabile. Per le prenotazioni nuove il dato arriva da Beds24.
- Scheda prenotazione: riquadro "Chi è", con le volte che è già stato qui, sconto, tariffa e le info di Booking sull'ospite. Le info si tolgono da sole nel giorno in cui scadono su Booking.
- La commissione letta sul portale vale più di quella stimata o arrivata da Smoobu.

## 1.1.2
- Statistiche: un soggiorno presente sia da Smoobu sia da Beds24 unisce gli importi delle due copie.

## 1.1.1
- Statistiche: riquadro per completare gli importi delle prenotazioni arrivate senza prezzo (Vrbo via calendario). Chi non ha l'importo non abbassa il prezzo medio.

## 1.1.0
- Nuova sezione **Statistiche**: incassato, commissioni, quanto resta, pulizie, tassa di soggiorno, notti, occupazione e prezzo medio, per portale, mese e anno; elenco ospite per ospite e file per Excel.
- Import completo da Smoobu dalla prima prenotazione, con pulizie, supplementi e commissioni. Resta anche dopo la disdetta.
- La pagina "Ospiti" ora si chiama **Adempimenti**.

## 1.0.6
- Ospiti: nel cruscotto si vede se Polizia e Comune sono collegati e se l'invio è automatico, e si cambia da lì.

## 1.0.5
- Collegamento con Motourist rifatto: cinque caselle spiegate, un solo pulsante che salva e prova. I codici di prova vengono riconosciuti e rifiutati.

## 1.0.4
- Check-in online: "Inizia" ora apre il modulo. Dalla 1.0.0 restava chiuso. Aggiunta una prova con un browser vero.

## 1.0.3
- Ospiti già registrati su un altro servizio: si possono copiare qui e completare senza scrivere all'ospite; schedina e Comune partono dal plugin.
- Messa in servizio: la conferma è nella pagina.

## 1.0.2
- Messa in servizio: si può partire anche prima di collegare Motourist; il plugin avvisa se si avvicina un arrivo e manca ancora.

## 1.0.1
- Giro di prova: le date del soggiorno restano ferme dall'inizio alla fine.

## 1.0.0
Versione definitiva: il plugin prende il posto di Smoobu, MyVikey, PriceLabs, MailPoet e dei vecchi plugin del sito.
- Assistente: può rispondere da solo ai messaggi semplici, prima, durante e dopo il soggiorno. Lo dice all'ospite nella prima risposta. Sconti, rimborsi, reclami, guasti, urgenze e ogni decisione restano a te. Al massimo otto risposte al giorno per prenotazione.
- Check-in dell'ospite: prima pagina con i passaggi da fare, il perché di ognuno e la scritta "Fatto" su quelli completati.
- Messaggi → Assistente → "Giro completo di prova": due ospiti inventati, Booking.com e Airbnb, dalla prenotazione al dopo partenza. Niente esce.
- Ospiti: "Ha già fatto il check-in altrove" ferma i promemoria. Il promemoria non parte se il link è arrivato negli ultimi due giorni.

## 0.48.1
- La lingua dell'ospite non si perde più quando la prenotazione passa da Smoobu a Beds24; a quelle già passate viene rimessa. Nella conversazione si può cambiare.

## 0.48.0
- Messaggi: nuovo modello "Nuovo check-in al posto di MyVikey", in sei lingue e con il link personale. Non parte mai da solo: lo scegli tu nella conversazione.

## 0.47.2
- Controllo sito: i file in più nella cartella principale si possono segnare come conosciuti (l'avviso torna solo se cambiano) e la pagina che mostra la configurazione del server si può togliere tenendone una copia.
- Corretto un errore quando un resto di plugin aveva un secondo plugin dentro.

## 0.47.1
- Controllo sito: si possono togliere anche le cartelle rimaste tra i plugin senza un plugin dentro, con nomi che il File Manager di Aruba non riesce a cancellare. Se il server non lascia, dice che cosa e perché.

## 0.47.0
- Messaggi: le email di una o due caselle si leggono e si risponde dal plugin e dall'app, insieme ad Airbnb, Booking.com e Vrbo. Avviso sul telefono, allegati, email nuove, copia nella posta inviata.
- Chi scrive dall'indirizzo di una prenotazione diretta finisce nella conversazione di quella prenotazione.
- Controllo sito: segnala i file PHP in più nella cartella principale.

## 0.46.3
- Casella che spedisce: la prova di accesso si fermava prima di controllare la password.

## 0.46.2
- Gli indirizzi con sigle aggiunte da Bing, newsletter, app e social aprono la pagina giusta.

## 0.46.1
- L'invito dentro gli articoli non finisce più tra un titoletto e il suo testo.

## 0.46.0
- Email: tutte quelle del sito possono partire dalla casella del dominio, in Prenotazione diretta → Email. Si accende solo se l'accesso riesce. Non serve più un altro plugin per spedire.
- Sito nuovo: tabella con la provenienza di visite e prenotazioni (Google, ChatGPT, portali, altri siti) e l'ultimo passaggio dei motori di ricerca e delle IA.
- Sito: la casa raccontata in breve, domande frequenti anche nella pagina della casa, titoli e dati per Google più precisi, invito a dormire a Casa Volterra dentro gli articoli.

## 0.45.1
- Controllo sito: non segnala più errori di plugin poi aggiornati, spenti o tolti. L'email dice subito che cosa non va.

## 0.45.0
- Google Analytics conta tutte le visite, anche di chi non accetta i cookie: le manda il server, senza cookie e senza indirizzo IP. Serve una chiave, in Sito nuovo → Google.
- La pagina privacy si aggiorna da sola quando cambia Analytics.

## 0.44.0
- Calendario Pulizie: la pagina di sempre, con lo stesso indirizzo, accesso e aspetto, ma con le prenotazioni di Casa Volterra Manager. Il vecchio plugin non serve più.
- Analytics: clic sulle pagine degli ospiti e inizio di una prenotazione, con gli stessi nomi usati finora.

## 0.43.0
- Google Analytics sul sito nuovo, solo per chi accetta: banner in italiano e inglese, scelta modificabile dal piede della pagina. Il codice arriva da Site Kit.
- Privacy: la parte sui cookie cambia se Analytics è acceso.

## 0.42.1
- I vecchi indirizzi degli articoli con la data portano all'articolo.
- Pagina non trovata con la grafica del sito, in italiano e inglese.

## 0.42.0
- Copia di sicurezza: database ogni notte, foto quando cambiano, un solo file da scaricare. Avviso se non riesce. Le foto dei documenti restano fuori.
- Vecchi indirizzi, verifica di Search Console, mappa del sito e avviso ai motori di ricerca dentro il plugin: Redirection, Rank Math e Site Kit non servono più.
- Articoli nuovi tradotti in inglese da Claude quando TranslatePress non c'è.
- Privacy con la grafica nuova e una parte sui cookie.

## 0.41.0
- Pagine dei QR in casa (benvenuto, guida) con la grafica del sito nuovo, in italiano e inglese, fuori da menu e Google. Testi in Casa Volterra → Sito nuovo.
- Chat di Sofia dal QR della TV con la grafica del sito.
- Il codice sconto può arrivare già scritto nel modulo di prenotazione.
- App: nuova scheda Altro con incassi, prezzi e articoli da approvare, recensioni, controllo sito; ospiti passati; colori del sito.
- App: le notifiche non si richiedono più a ogni apertura e lo stesso telefono compare una volta sola.

## 0.40.2
- News: al posto dei loghi minuscoli ingranditi, una foto di Volterra. I codici di plugin tolti non compaiono più nelle pagine.

## 0.40.1
- Si tolgono anche i plugin con cartelle illeggibili. Via l'avviso del vecchio tema che chiedeva di rimettere Hotel Booking e Jetpack.

## 0.40.0
- Controllo sito: plugin spenti e file dimenticati si tolgono dal sito tenendone una copia chiusa, da rimettere con un clic. Impostazioni e dati restano.

## 0.39.4
- La mappa per Google di Rank Math non usa più la copia conservata.

## 0.39.3
- Calendario pulizie, guida, giochi TV e pagina di benvenuto fuori da Google anche col sito attuale.

## 0.39.2
- Registro errori spostato in un file che dal web non mostra nulla, anche sui server che ignorano .htaccess.

## 0.39.1
- La pagina dell'appartamento del sito attuale resta anche senza Hotel Booking. Registro errori chiuso al pubblico con un pulsante. XML-RPC chiuso quando non c'è Jetpack.

## 0.39.0
- Controllo sito: ogni settimana cerca falle conosciute, file modificati o estranei, accessi deboli, pagine rotte e collegamenti che non funzionano. Avvisa solo se c'è un problema nuovo. Mostra anche dove è usato ogni plugin.
- Blocca la richiesta che sfrutta la falla critica di Hotel Booking (CVE-2023-5991), nasconde i nomi utente e impedisce di modificare il codice dalla bacheca.

## 0.38.0
- Il sito nuovo si accende e si spegne come un tema: Aspetto → Temi → Casa Volterra. Il tema di prima resta e si riattiva quando vuoi.

## 0.37.1
- Storico della tassa: lo stesso soggiorno registrato due volte in MyVikey entra una volta sola.

## 0.37.0
- Rimborso della tassa di soggiorno dalla scheda dell'ospite: tutta, per persona o un importo a scelta. I rimborsi fatti su Stripe si registrano da soli.

## 0.36.2
- Come arrivare, informazioni del giorno prima, benvenuto e ringraziamento restano nell'elenco, spenti: si riaccendono quando servono.

## 0.36.1
- Meno messaggi: quando accetti i documenti ne parte uno solo, con accesso, parcheggio, Wi-Fi e guida. Uno solo anche prima della partenza.

## 0.36.0
- Messaggi rifatti sui testi già usati con MyVikey e Smoobu. Il giorno prima dell'arrivo l'ospite riceve indirizzo, orari, codice, parcheggio e Wi-Fi.
- Codice e Wi-Fi entrano nei messaggi solo a documenti accettati e a ridosso dell'arrivo.

## 0.35.6
- Messaggi agli ospiti più completi: vigilia, partenza e ringraziamento, in sei lingue.

## 0.35.5
- Pagina privacy: si pubblica con un pulsante, in italiano e inglese, e si collega da sola.

## 0.35.4
- Storico della tassa di soggiorno da MyVikey, nel Registro tassa, con CSV.

## 0.35.3
- Importazione: legge anche il file grezzo di MyVikey e non crea doppioni (un solo ospite per arrivo).

## 0.35.2
- Importazione: il cognome da solo si completa con il nome intero.

## 0.35.1
- Recensioni: pagine successive, abbinamento per nome e periodo quando manca la prenotazione, messaggio privato di Airbnb indicato come tale.
- Ospiti: unite le schede doppie con nome e cognome identici.

## 0.35.0
- Check-in: l'ospite scrive la sua email e può spuntare le promozioni riservate, con dati mai ceduti a terzi. Il sì vale subito e resta la prova del testo letto.
- L'email vera non viene più coperta da quella finta del portale.
- Ospiti e offerte: importazione da MailPoet. Chi si era cancellato resta cancellato.

## 0.34.0
- Garanzia di prezzo: il preventivo del sito resta sempre sotto ogni portale, pulizie e supplementi compresi. Confronto data per data in Prenotazione diretta.
- Ospiti e offerte: rubrica di chi ha già soggiornato, importazione da MyVikey (CSV o Excel) e dalle prenotazioni.
- Recensioni di Booking.com e Airbnb lette da Beds24 e collegate all'ospite.
- Offerte per email solo a chi le ha chieste e confermate, con voto minimo, codice sconto e cancellazione con un clic.
- Casella facoltativa nel check-in e pagina di iscrizione.

## 0.33.1
- Guida: la mappa non cattura più lo scorrimento della pagina.

## 0.33.0
- Guida ospiti rifatta: testata con mappa e lingua, foto con benvenuto e meteo, ricerca, riquadri con icone, sezioni a tutta pagina, mappa e indicazioni. Colore modificabile.
- Messaggi automatici: elenco in ordine di invio, giorni e ora scelti da te, sei lingue, anteprima, prova per email.
- Nuovi messaggi: tre promemoria del check-in, "Check-in completato", benvenuto del giorno di arrivo. Riscritti prenotazione ricevuta e guida.
- Nuovi segnaposto {countdown} e {host}. Email agli ospiti con testata e pulsanti.
- Le prenotazioni Vrbo non compaiono più due volte.

## 0.32.2

- ScreenTV: il confronto ignora l'etichetta invisibile di Really Simple SSL.

## 0.32.1

- ScreenTV: il confronto dice quale riga è cambiata e non segnala più i commenti con l'ora scritti dalla cache.

## 0.32.0

- Prenotazioni: quando una prenotazione arriva da Beds24, la copia di Smoobu non compare più nell'elenco e non torna se la prenotazione viene spostata o cancellata. Resta salvata.
- Supplemento ospiti: per Airbnb e Booking.com la pagina spiega dove impostarlo nel portale, senza più toccare i loro prezzi giornalieri.

## 0.31.0

- Prezzi: copia da Smoobu dei prezzi attuali, con confronto prima di sostituirli.

## 0.30.0

- Supplemento per il terzo e quarto ospite: in euro o percentuale, uguale su sito e portali, con invio a Beds24 e consiglio calcolato sui tuoi costi. I bambini sotto l'età scelta (12 anni) non pagano.

## 0.29.0

- Check-in: contratto di soggiorno con firma tramite due codici per email, uno per il contratto e uno per le clausole da approvare a parte. Testo modificabile, copia all'ospite, prova cifrata in archivio. Spento finché non lo accendi.

## 0.28.4

- Aggiornamenti: seconda strada quando GitHub limita le richieste dell'hosting.

## 0.28.3

- Condizioni di prenotazione: si pubblicano con un pulsante all'indirizzo già in uso, in italiano e inglese; le vecchie restano in archivio privato.

## 0.28.2

- La vecchia pagina pubblica "La tua Guida Personale" passa in privato: chi apre il vecchio link trova un avviso.

## 0.28.1

- Copia delle traduzioni inglesi corretta.

## 0.28.0

- Sito nuovo: indirizzi veri, uguali a quelli di oggi, con rimandi per le pagine che spariscono, mappa per Google e prova riservata a chi gestisce. Il sito pubblico non cambia.
- Articoli e pagine in inglese, copiati dalle traduzioni di TranslatePress.

## 0.27.0

- Accesso dal telefono con il solo codice, dopo il primo accesso completo su quel telefono. Vale 90 giorni dall'ultimo uso, si annulla cambiando password o da Sicurezza.

## 0.26.2

- Accesso con authenticator: se il codice parte due volte (da solo alla sesta cifra e poi col pulsante) si entra lo stesso, invece di tornare a utente e password.
- Chi è già dentro e apre la pagina di login va in bacheca.

## 0.26.1

- Sito nuovo: niente barra di scorrimento nelle news, foto degli articoli a tutta larghezza, testi vecchi ripuliti.

## 0.26.0 — sito nuovo, rifatto sullo stile di quello attuale

- Foto a scorrimento con la ricerca in alto, contatori, stanze a slide, icone dei servizi, galleria, vicinanze, eventi, news, calendario.
- Pagine: La casa, Servizi, Cosa vedere (con le quattro pagine già scritte), Eventi, News, articolo, Contatti.
- Eventi dal radar e news dal generatore di articoli, che ora sceglie da solo la categoria.
- Foto alleggerite in WebP. Ancora solo in anteprima.

## 0.25.0 — sito nuovo, in anteprima

- Pagina unica in italiano e inglese, senza Elementor, temi o caratteri da altri siti. Prezzi, date, regole, eventi e domande arrivano dal plugin. La vede solo chi gestisce.
- Pagina "Sito nuovo" per cambiare testi e foto.

## 0.24.0 — foto e notizie negli articoli

- Foto importate da sole nella libreria: da Wikimedia Commons con licenza libera, con autore e licenza sotto; dalla pagina dell'evento solo per i siti che ti hanno dato il permesso.
- Rubrica Novità da Volterra, spenta.

## 0.23.0 — articoli ed eventi

- Nuovo modulo Articoli: l'IA cerca sul web e prepara una bozza, tu la leggi e la pubblichi. Entra solo ciò che ha una fonte vista davvero e, per gli eventi, una data nel periodo. Se c'è troppo poco non scrive nulla.
- Le rubriche possono aggiornare sempre la stessa pagina invece di crearne una nuova ogni volta.
- Eventi passati: avviso in cima e, dopo 30 giorni, fuori da Google.
- `[cvm_eventi]`: elenco degli eventi approvati nel radar, con dati per Google, senza usare l'IA.

## 0.22.1 — supplemento ospiti in euro o in percentuale

- Prenotazione diretta: il supplemento per ogni ospite in più può essere in euro a notte o in percentuale sul prezzo della notte.
- L'esempio di conto usa date libere e prezzi veri del calendario, per 2, 3 e 4 ospiti.

## 0.22.0 — ospiti della TV dalle prenotazioni, prezzi più chiari

- ScreenTV: nome, date e guida dell'ospite si possono prendere dalle prenotazioni del plugin invece che da Smoobu. Spento; la pagina mostra il confronto campo per campo. Si accende solo dopo il passaggio della TV.
- Prenotazione diretta: unità accanto a ogni importo, spiegazioni più chiare e un esempio di conto con i valori salvati.

## 0.21.0 — ScreenTV pronto, ancora spento

- Dentro il plugin c'è la copia identica del TV Launcher 4.3.0. Resta spenta finché non si fa il passaggio: la TV continua con il vecchio plugin.
- Pagina ScreenTV: confronto del codice, giorni senza ospiti, passaggio con fotografia prima e confronto dopo, ritorno al vecchio con un clic.
- I due non possono essere accesi insieme: se si riaccende il vecchio da Plugin, il nuovo si spegne da solo.

## 0.20.0 — pulizie

- Nuovo modulo Pulizie: programma dalle prenotazioni, note, pulizie in più, conti del mese con confronto della fattura, tariffe con data, voti. Copia i voti e il costo dal vecchio Calendario Pulizie senza toccarlo.
- App anche per chi pulisce, con il suo account: vede solo le pulizie, segna "Fatta", segnala problemi, riceve notifiche se qualcosa cambia.
- Avviso quando finisce il credito Anthropic.

## 0.19.0 — chat nella guida personale

- L'ospite con la guida aperta può fare domande: l'assistente risponde da solo, nella sua lingua, con le stesse schede dei messaggi e senza conoscere codici o password.
- Quello che richiede una persona arriva a chi gestisce per email e notifica. Conversazioni in Messaggi → Chat della guida e nell'app.
- Limiti giornalieri per prenotazione e per tutto il sito.

## 0.18.0 — app per il telefono, assistente a schede

- App da mettere sulla schermata Home, con notifiche cifrate per messaggi, prenotazioni, documenti e problemi. Pagina "App per il telefono" con codice QR.
- Assistente: quello che il sito sa già si legge da impostazioni e guida; il resto sta in schede da accendere, spegnere e modificare. Elenco di ciò che non sapeva, ricerca web facoltativa, urgenze riconosciute anche senza IA.

## 0.10.0 — pagina unica Ospiti

- **Ospiti** riunisce check-in online, documenti, Polizia, Comune, ricevute e registro della tassa. Il vecchio menu Adempimenti porta qui.
- **Cruscotto**: chi non ha iniziato, chi è a metà e cosa gli manca, chi aspetta la tua accettazione, cosa c'è da inviare, chi è a posto. Ogni riquadro filtra l'elenco.
- **Ricerca** per nome, cognome, numero di prenotazione del portale, email, telefono e data, anche senza accenti; ad archivio aperto anche tra le persone registrate.
- **Promemoria** con un clic a chi non ha finito.
- **Comune (Motourist)**: statistiche e imposta di soggiorno con il web service ufficiale, insieme alla Polizia. Aggiornamento se il soggiorno cambia, cancellazione, rilettura dal portale. Al Comune non vanno nomi né documenti.
- Il check-in chiede la residenza, che serve alle statistiche.
- **Prenotazioni in arrivo da Smoobu**, in sola lettura, ogni ora. Quando i portali passano a Beds24, check-in e link già mandati seguono la prenotazione.

## 0.9.1

- Avviso ben visibile se le informazioni per l'ospite non sono partite.

## 0.9.0 — accetti una volta, parte tutto da solo

- L'ospite completa dati, tassa e foto del documento, poi aspetta. Tu guardi le foto e premi **Accetta e manda tutte le informazioni**: la guida si apre e il messaggio parte da solo, dal portale o per email. Tolto il pulsante "Sono alla porta".
- Il testo del messaggio si modifica in *Messaggi → Messaggi automatici*, "Tutte le informazioni".
- Un solo avviso per te, quando l'ospite ha finito (email ed evento `checkin_ready` in Home Assistant). Se vuoi, l'accettazione si può spegnere.
- Codice dell'authenticator in sei caselle: si incolla e si invia da solo alla sesta cifra.

## 0.8.0 — documento, arrivo alla porta, accesso con codice

- **Niente videochiamate.** Il terzo passo del check-in è la foto del documento, fronte e retro (una sola pagina per il passaporto). Il telefono rifiuta foto mosse, scure, piccole o con riflessi; se sono senza colore, la scheda segnala una possibile fotocopia.
- **Stripe Identity** (facoltativo, a pagamento): verifica che il documento sia autentico e fisicamente presente. Se non è disponibile, l'ospite passa alle foto.
- Le foto sono cifrate, si vedono solo ad archivio aperto e si cancellano con la ricevuta della Polizia o 7 giorni dopo la partenza.
- **Sono alla porta**: l'ospite preme il pulsante, tu ricevi un'email (e l'evento `guest_at_door` in Home Assistant), guardi la telecamera e confermi. Il codice compare da solo sul suo telefono.
- **Accesso a WordPress con lo stesso codice** dell'archivio, per gli amministratori. Si attiva da *Archivio aperto → Sicurezza*.
- Copia della chiave di cifratura con un pulsante.

## 0.7.0 — Alloggiati Web, ricevute e archivio protetto

- **Archivio protetto**: dati degli ospiti e ricevute si aprono solo con il codice di un'app authenticator, oltre alla password di WordPress. Resta aperto 15 minuti. Codici di recupero, blocco dopo 5 errori, avvisi per email, registro degli accessi. Telefono e codici persi: `define( 'CVM_VAULT_RESET', true );` in wp-config.php.
- **Schedine per la Polizia** (*Adempimenti*): compilate dal check-in, controllate con le tabelle ufficiali e poi inviate, con un clic o in automatico. Mai due invii della stessa prenotazione; se la rete cade durante l'invio decidi tu.
- **Ricevute** scaricate da sole, cifrate, mai cancellate, nemmeno disinstallando il plugin. Recupero degli ultimi 30 giorni.
- **Check-in di prova** per vedere e pagare come un ospite.
- Aggiornamenti: la nuova versione si vede subito in Bacheca → Aggiornamenti.

## 0.6.1

- Check-in: i dati degli ospiti di base **non si cancellano mai** (0 giorni). La cancellazione parte solo se imposti un numero di giorni. Riaprire il modulo conserva i dati finché l'ospite non invia quelli corretti.
- Tassa di soggiorno: chi ha 12 anni compiuti paga; l'esenzione vale *sotto* l'età impostata.

## 0.6.0 — check-in online e tassa di soggiorno

- **Nuovo modulo Check-in**: una pagina personale per ogni prenotazione, in sei lingue, dove l'ospite inserisce i dati di tutti e paga la tassa di soggiorno con carta (Stripe). Finiti i due passi, la guida si apre da sola.
- **Regole della tassa modificabili**: tariffa, nuova tariffa con data di inizio, notti massime, età, esenzioni (anche aggiunte da te), portali che la incassano già.
- **Riconoscimento**: il codice della cassetta compare solo dopo che hai premuto *Identità verificata*. Si può disattivare.
- **Dati degli ospiti** cifrati nel database, mai mostrati di nuovo sulla pagina pubblica né nelle email, cancellati dopo i giorni scelti. Nel registro della tassa restano solo i totali.
- Pagina *Check-in* con arrivi, incasso a mano, riapertura del modulo e registro mensile della tassa.
- Messaggi: il ringraziamento contiene il link del check-in, il promemoria salta chi ha già finito.

## 0.5.0 — guida ospiti

- **Nuovo modulo Guida ospiti**: una pagina personale per ogni prenotazione, a sezioni da aggiungere, ordinare, accendere e spegnere, ognuna visibile prima, durante o dopo il soggiorno. Aggiunte facoltative: check-in, mappa, meteo, WhatsApp, recensione, prossimo soggiorno.
- **Lingue**: scrivi in italiano, Claude traduce in inglese, tedesco, francese, spagnolo e olandese. Traduzioni salvate, correggibili, segnalate quando il testo originale cambia; scartate se alterano link o segnaposto.
- **Codice della cassetta e password Wi-Fi** cifrati, fuori dai testi. Il codice si vede solo a guida sbloccata, da poche ore prima del check-in fino al check-out.
- Il messaggio con la guida aspetta lo sblocco (a mano per ora, automatico con il check-in online).
- Aggiornamenti: *Verifica di nuovo* controlla subito GitHub.

## 0.4.0 — messaggi con gli ospiti

- **Nuovo modulo Messaggi**: conversazioni di Airbnb, Booking.com e Vrbo via Beds24, email per le prenotazioni dirette, avviso per email quando scrive un ospite.
- **Messaggi automatici** in italiano e inglese: conferma, richiesta documenti, istruzioni di arrivo, guida, promemoria di partenza, ringraziamento. Ognuno spento, da approvare o automatico. L'interruttore generale parte **spento**.
- Protezioni: mai due volte lo stesso messaggio, nessun arretrato per le prenotazioni importate, niente invii notturni, stop se manca un segnaposto o la prenotazione è cancellata, nessuna ripetizione automatica se l'esito è incerto.

## 0.3.1

- **Disponibilità**: letta da `/inventory/rooms/availability` di Beds24. Nota: su un account Beds24 appena creato la disponibilità può risultare 0 ovunque finché non viene creata la prima prenotazione o il primo blocco.
- **Radar**: due edizioni con lo stesso nome nella stessa scansione (Palio di Siena a luglio e ad agosto) restano due eventi distinti.

## 0.3.0 — prezzi dinamici, prezzi per portale, radar eventi

- **Nuovo modulo Prezzi** con la pagina *Prezzi* (Proposte, Regole, Portali, Eventi e radar).
- **Prezzi dinamici**: base di stagione × giorno della settimana × evento × ritmo di prenotazione × anticipo × notti isolate × mercato, sempre tra minimo e massimo (tetto più alto nei giorni di evento), con passo massimo di variazione, arrotondamento che non scavalca i limiti e minimo assoluto. Ogni notte ha i suoi motivi in chiaro.
- Modalità *Propone* (applichi tu, anche solo i giorni scelti), *Automatico* (con email di riepilogo facoltativa) e *Spento*. Ricalcolo ogni notte e dopo ogni prenotazione.
- Stagioni anche a cavallo dell'anno; festività italiane con la notte prima e Pasqua calcolata; notti isolate con sconto e soggiorno minimo pari al buco.
- **Un prezzo per ogni portale**: ricarico %, copertura della commissione, ritocco fisso, minimo e massimo per Airbnb, Booking.com, Vrbo ed Expedia, inviati a Beds24 nei prezzi giornalieri dedicati insieme al prezzo base. Riallineamento automatico quando cambiano le regole; controllo "Prezzi dei portali" nella verifica Beds24.
- **Blocco dei prezzi**: i prezzi messi a mano dal calendario restano bloccati (🔒) finché non li sblocchi; nel calendario si vedono i prezzi che vanno ai portali e quali giorni hanno una proposta.
- **Eventi e radar con Claude**: eventi a mano o trovati sul web da Claude (chiave Anthropic cifrata), da approvare o approvati da soli se sicuri, con fonte, affidabilità, storia, aggiornamento delle date, tetto di scansioni e consumo del mese.
- **Apprendimento**: misura dell'effetto vero di ogni evento passato (ricavo per notte contro le settimane intorno), stima corretta e riproposta l'anno dopo per gli eventi ricorrenti; categorie che imparano dagli eventi misurati.
- *Collegamenti → Canali* ora tiene solo etichette, colori e commissioni: i ricarichi stanno in *Prezzi → Portali*.
- Widget di prenotazione: la lingua di default segue il browser dell'ospite.

## 0.2.0 — fase M2 (prenotazione diretta) e moduli

- **Un plugin a moduli**: nuova pagina *Moduli* per accendere e spegnere Beds24, iCal, Smoobu, Home Assistant e Prenotazione diretta; i moduli delle fasi future sono già elencati.
- **Verifica Beds24**: controllo guidato di permessi, camera, prenotazioni, dati ospiti, importi, portali riconosciuti, prezzi, scrittura prezzi, blocco di prova, messaggi, webhook, crediti API e sincronizzazione.
- **Prenotazione diretta con Stripe**: disponibilità e prezzi da Beds24 con sconto diretto, regole di soggiorno (minimo, massimo, anticipo, giorni di arrivo e partenza), sconti settimana e mese, codici sconto, pulizie, ospiti in più, animali, servizi extra.
- Pagamento su Stripe Checkout, date bloccate in Beds24 durante il pagamento, conferma da webhook firmato o al ritorno dell'ospite, liberazione automatica delle date non pagate.
- Acconto e saldo automatico sulla carta salvata con nuovi tentativi ed email con link di pagamento; cauzione con pre-autorizzazione; rimborsi e cancellazioni (anche dall'ospite, secondo le tue regole).
- Pagina *La tua prenotazione* per l'ospite; email in italiano e inglese con testi modificabili; avvisi a te.
- Shortcode `[cvm_booking]`, `[cvm_calendar]`, `[cvm_search]`, `[cvm_booking_manage]`, blocco Gutenberg e iframe per altri siti con altezza automatica.
- Aspetto personalizzabile (colori, angoli, carattere, disposizione, tema chiaro/scuro, CSS) con anteprima; tutti i testi in italiano e inglese modificabili.
- Calendario: stato "In pagamento" per le prenotazioni dal sito; nella scheda della prenotazione pagamenti, rimborsi, saldo, cauzione e cancellazione.

## 0.1.0 — fase M1 (fondamenta)

- Calendario prenotazioni (mese e agenda) con colori per canale, prezzi e soggiorno minimo per giorno, pannello dettagli, blocco date e prezzi da selezione.
- Connettore Beds24 API v2: codice invito, rinnovo token, prenotazioni, prezzi, blocchi. Modalità simulazione attiva finché non si collega l'account.
- Calendari iCal in ingresso (riserva) e feed iCal in uscita senza dati personali.
- Import dello storico da Smoobu con firma HMAC.
- API per Home Assistant (stato con token, webhook in uscita, pacchetto YAML).
- Cruscotto, elenco prenotazioni con esportazione CSV, Collegamenti, Impostazioni, Strumenti con registro attività.
- Credenziali cifrate, ruolo "Casa Volterra · Staff", aggiornamenti dalle release GitHub.
