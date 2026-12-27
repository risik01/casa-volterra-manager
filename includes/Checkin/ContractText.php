<?php
namespace CVM\Checkin;

defined( 'ABSPATH' ) || exit;

/** Testo di partenza del contratto di soggiorno. Si cambia da Adempimenti → Impostazioni; le parti tra [parentesi quadre] vanno decise prima di accenderlo. */
final class ContractText {

	public const IT = <<<'T'
### 1. Parti
Locatore: {titolare}, {indirizzo}, email {email}{cf}.
Conduttore: {ospite}, ospite principale indicato nel check-in online, che firma anche per le persone che alloggiano con lui e risponde del loro comportamento.

### 2. Oggetto e durata
Il locatore concede in locazione, solo per finalità turistiche, l'appartamento {casa}, {indirizzo}, CIN {cin}, arredato e con le dotazioni descritte nell'annuncio.
La locazione vale dal {arrivo}, ore {ora_arrivo}, al {partenza}, ore {ora_partenza}. Non si rinnova da sola e non dà diritto alla residenza. Il contratto è regolato dall'articolo 1, comma 2, lettera c), della legge 431/1998, dall'articolo 53 del Codice del turismo e dagli articoli 1571 e seguenti del codice civile.

### 3. Prezzo e rapporto con il portale
Prezzo, pagamenti e cancellazione sono quelli della prenotazione. Se la prenotazione è stata fatta su un portale, le condizioni accettate su quel portale restano valide e prevalgono in caso di contrasto. L'imposta di soggiorno non è compresa, salvo diversa indicazione.

### 4. Registrazione di tutti gli ospiti
La legge impone di identificare e comunicare alla Questura tutte le persone alloggiate. Prima di entrare il conduttore deve quindi:
- registrare nel check-in online ogni persona che dormirà nell'appartamento, minori compresi;
- fornire dati veri e completi, uguali a quelli dei documenti;
- permettere al locatore di verificare l'identità degli ospiti all'arrivo;
- comunicare subito ogni cambiamento, prima che una nuova persona pernotti.
Senza registrazione e verifica il locatore non può consegnare le chiavi. Il conduttore sa che dichiarare dati falsi può costituire reato.

### 5. Persone non registrate
Possono pernottare al massimo {max} persone, tutte registrate. Chi non è registrato non può pernottare.
Se il locatore scopre persone non registrate, può chiedere di registrarle subito, se il numero massimo lo consente, oppure di farle uscire. Può inoltre segnalare il fatto alle autorità competenti.

### 6. Conseguenze di dati falsi od omessi
Se il conduttore omette ospiti o fornisce dati falsi, rimborsa al locatore i danni e le spese documentate che ne derivano direttamente, comprese le ragionevoli spese di assistenza legale.
Il rimborso non è dovuto per la parte causata da una mancanza del locatore. Restano escluse le sanzioni penali, che sono personali.

### 7. Uso della casa
Il conduttore usa l'appartamento con cura e rispetta queste regole:
- niente animali;
- niente fumo in tutta la casa;
- niente feste o eventi;
- niente rumori che disturbino i vicini, in particolare dalle [22:00] alle [8:00];
- il camino non si accende, per sicurezza;
- codici e chiavi non si danno a persone non registrate;
- niente subaffitto e niente cessione della prenotazione senza consenso scritto;
- rifiuti separati come indicato nella guida.
All'esterno c'è una telecamera che inquadra solo gli accessi. All'interno non ci sono telecamere.

### 8. Stato dell'appartamento
Il conduttore segnala guasti, mancanze o danni già presenti entro [12] ore dall'ingresso, con un messaggio e, se possibile, una foto. La mancata segnalazione non toglie il diritto di dimostrare che il danno esisteva già.

### 9. Danni
Il conduttore restituisce l'appartamento come lo ha ricevuto, salvo il normale consumo. Risponde dei danni e delle perdite avvenuti durante il soggiorno, anche se causati dalle persone che ha fatto entrare, a meno che provi che la causa non dipende da lui (articoli 1588 e 1590 del codice civile).
Dopo la partenza la procedura è questa:
1. Il locatore comunica i danni entro [14] giorni, con foto e preventivo, fattura o prezzo di sostituzione. Per i danni non visibili il termine parte da quando li scopre.
2. Il conduttore può rispondere entro [10] giorni.
3. Il conduttore paga il costo documentato di riparazione o sostituzione entro [15] giorni dalla richiesta definitiva. Per i beni usati si tiene conto del loro valore al momento del danno.
Per le prenotazioni dai portali si usa prima la procedura danni del portale. Quanto già rimborsato dal portale o dall'assicurazione non si chiede due volte.

### 10. Spese per il recupero
Se il conduttore non paga una somma dovuta neppure dopo una richiesta scritta con almeno [15] giorni di tempo, rimborsa anche le spese documentate, necessarie e ragionevoli per recuperarla, comprese quelle dell'avvocato prima della causa. Se si arriva in tribunale, le spese di causa le decide il giudice.

### 11. Partenza in ritardo
Chi lascia l'appartamento dopo le {ora_partenza} senza accordo risponde dei danni documentati causati dal ritardo, compresi quelli verso le pulizie e gli ospiti successivi.

### 12. Violazioni gravi
Il contratto si risolve, ai sensi dell'articolo 1456 del codice civile, quando il locatore comunica per iscritto di volersi avvalere di questa clausola per uno di questi motivi:
- persone non registrate che il conduttore rifiuta di registrare o far uscire;
- dati o documenti falsi;
- più di {max} persone che pernottano;
- feste, attività illecite o danni gravi volontari.
In questi casi il conduttore deve lasciare l'appartamento. Se rifiuta, il locatore si rivolge alle autorità e al giudice.

### 13. Obblighi del locatore
Il locatore consegna l'appartamento pulito, sicuro e conforme all'annuncio, e interviene in tempi ragionevoli sui guasti. Entra durante il soggiorno solo con l'accordo dell'ospite o per un'emergenza. Nessuna clausola limita la sua responsabilità per dolo, colpa grave o danni alle persone.

### 14. Dati personali
I dati sono trattati come spiegato nell'informativa privacy, che il conduttore riceve prima di inserirli. La firma del contratto non è un consenso all'uso dei dati per pubblicità.

### 15. Legge e giudice
Si applica la legge italiana. Se il conduttore è un consumatore, restano ferme le tutele di legge e il giudice competente è quello previsto per lui. Se la versione tradotta è diversa, prevale quella italiana, salvo le tutele inderogabili.
T;

	public const EN = <<<'T'
### 1. Parties
Landlord: {titolare}, {indirizzo}, Italy, email {email}{cf}.
Tenant: {ospite}, the main guest named in the online check-in, who also signs for the people staying with them and is responsible for their conduct.

### 2. Property and period
The landlord lets the apartment {casa}, {indirizzo}, CIN {cin}, for tourist purposes only, furnished and equipped as described in the listing.
The rental runs from {arrivo}, {ora_arrivo}, to {partenza}, {ora_partenza}. It does not renew automatically and gives no right of residence. The contract is governed by article 1, paragraph 2, letter c) of Italian law 431/1998, article 53 of the Italian Tourism Code and articles 1571 and following of the Italian Civil Code.

### 3. Price and booking platform
Price, payments and cancellation are those of the booking. If you booked through a platform, the terms you accepted there remain valid and prevail in case of conflict. The tourist tax is not included unless stated otherwise.

### 4. Registration of all guests
The law requires everyone staying in the house to be identified and reported to the police. Before entering, the tenant must therefore:
- register in the online check-in every person who will sleep in the apartment, including minors;
- give true and complete details, matching the identity documents;
- allow the landlord to verify the guests' identity on arrival;
- report any change immediately, before a new person stays overnight.
Without registration and verification the landlord cannot hand over the keys. The tenant is aware that giving false details may be a criminal offence.

### 5. Unregistered people
At most {max} people may stay overnight, all of them registered. Anyone who is not registered may not stay overnight.
If the landlord discovers unregistered people, they may ask for them to be registered at once, if the maximum number allows it, or to leave. They may also report the matter to the authorities.

### 6. Consequences of false or missing details
If the tenant omits guests or gives false details, they reimburse the landlord for the documented damage and costs that directly result, including reasonable legal assistance costs.
No reimbursement is due for any part caused by the landlord's own failure. Criminal penalties are excluded, as they are personal.

### 7. Use of the house
The tenant uses the apartment with care and follows these rules:
- no pets;
- no smoking anywhere in the house;
- no parties or events;
- no noise that disturbs the neighbours, in particular from [22:00] to [8:00];
- the fireplace must not be lit, for safety reasons;
- codes and keys must not be given to unregistered people;
- no subletting and no transfer of the booking without written consent;
- waste must be sorted as explained in the guide.
There is a camera outside that covers the entrances only. There are no cameras inside.

### 8. Condition of the apartment
The tenant reports any faults, missing items or existing damage within [12] hours of entering, by message and, if possible, with a photo. Failing to report does not remove the right to prove that the damage was already there.

### 9. Damage
The tenant returns the apartment as they received it, except for normal wear. They are liable for damage and loss occurring during the stay, including that caused by people they let in, unless they prove that the cause is not attributable to them (articles 1588 and 1590 of the Italian Civil Code).
After departure the procedure is as follows:
1. The landlord reports the damage within [14] days, with photos and a quote, invoice or replacement price. For hidden damage the period starts when it is discovered.
2. The tenant may reply within [10] days.
3. The tenant pays the documented cost of repair or replacement within [15] days of the final request. For used items, their value at the time of the damage is taken into account.
For platform bookings the platform's damage procedure is used first. Amounts already refunded by the platform or by insurance are not claimed twice.

### 10. Recovery costs
If the tenant does not pay an amount due even after a written request giving at least [15] days, they also reimburse the documented, necessary and reasonable costs of recovering it, including lawyer's fees before any lawsuit. If the matter goes to court, the judge decides on the costs of the case.

### 11. Late departure
Anyone who leaves the apartment after {ora_partenza} without agreement is liable for the documented damage caused by the delay, including that affecting cleaning and the next guests.

### 12. Serious breaches
The contract is terminated, under article 1456 of the Italian Civil Code, when the landlord states in writing that they are invoking this clause for one of these reasons:
- unregistered people whom the tenant refuses to register or ask to leave;
- false details or documents;
- more than {max} people staying overnight;
- parties, illegal activities or serious intentional damage.
In these cases the tenant must leave the apartment. If they refuse, the landlord will turn to the authorities and the courts.

### 13. Landlord's obligations
The landlord hands over the apartment clean, safe and as described in the listing, and deals with faults within a reasonable time. During the stay they enter only with the guest's agreement or in an emergency. No clause limits their liability for wilful misconduct, gross negligence or personal injury.

### 14. Personal data
Personal data are processed as explained in the privacy notice, which the tenant receives before entering them. Signing the contract is not consent to the use of data for advertising.

### 15. Law and court
Italian law applies. If the tenant is a consumer, statutory protections remain in place and the competent court is the one provided for them by law. If the translated version differs, the Italian one prevails, subject to mandatory protections.
T;
}
