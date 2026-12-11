# Welora marketing site

Sito commerciale per `welora.it`, con front-end statico e endpoint PHP per il form di contatto.

La landing è impostata per il **pre-lancio hospitality** e presenta Welora come gestionale completo e accessibile dalla singola struttura al multi-sede. La comunicazione distingue la base Welora, i costi dei provider esterni e il futuro servizio Digital Receptionist.

## Posizionamento corrente

Target prioritario:

- B&B e affittacamere;
- hotel e residence;
- appartamenti e affitti brevi;
- strutture con servizi o vendite aggiuntive;
- gruppi multi-sede.

Messaggio principale:

> Tutto ciò che serve alla tua struttura. In un solo gestionale.

Welora Base costa €29/mese + IVA e include tutte le funzioni e 1 canale OTA; ogni canale aggiuntivo costa €10/mese + IVA. Si paga in più solo ciò che ha un costo reale, senza moduli o piani superiori.

Digital Receptionist è presentato come **servizio futuro separato**.

## Pre-lancio

Data obiettivo comunicata: **15 febbraio 2027**.

La data resta subordinata al superamento dei collaudi critici del prodotto e dei provider necessari.

## Anteprima locale

Per provare anche il form PHP:

```bash
php -S 127.0.0.1:8080
```

Aprire `http://127.0.0.1:8080`. Per verificare l'invio reale serve un SMTP configurato (vedi sotto) oppure `mail()` attivo sul server locale.

Per una sola anteprima grafica resta possibile usare un server statico, ma `contact.php` non funzionerà.

## Hosting

Dall'11/12/2026 il sito si sposta sul server di produzione di Welora: contenitore Apache e PHP 8.4, rilascio automatico da `main` con i controlli «Sito» verdi. Come funziona, come si installa e come si ferma: [`docs/PRODUZIONE.md`](docs/PRODUZIONE.md). Ogni modifica passa da una PR: niente più commit diretti su `main`.

La landing può essere servita come HTML statico, ma i form richiedono un hosting con **PHP 8.1+**. GitHub Pages non esegue PHP e quindi non è adatto come hosting finale.

### Invio email (SMTP)

Le email del sito (notifica interna e conferma al cliente) partono via **SMTP autenticato** con PHPMailer (`lib/PHPMailer`, v6.12.0, senza Composer) tramite `lib/welora-mailer.php`. Così il mittente di busta è la casella autenticata e SPF, DKIM e DMARC risultano allineati su `welora.it`.

Con `mail()` di PHP, su Aruba il mittente di busta risultava un indirizzo Gmail invece di welora.it: SPF softfail e punteggio mail-tester 5.9/10 (ottobre 2026).

Sul server **basta la password** della casella `commerciale@welora.it`: server, porta, cifratura e utente sono già nel codice (`out.postassl.it`, 465, SSL, `commerciale@welora.it`), verificati dal server di produzione. Per la posta Aruba Business `smtps.aruba.it` non va: rifiuta il login con 535.

La password si legge, in ordine di priorità, da:

1. variabile d'ambiente `SMTP_PASS` (con `SMTP_HOST`, `SMTP_PORT`, `SMTP_SECURE`, `SMTP_USER`, `SMTP_FALLBACK_MAIL` facoltative);
2. file `/var/www/vhosts/welora.it/welora-mail-config.php`, nella cartella che contiene `httpdocs` (consigliato, fuori dal web);
3. file `httpdocs/private/mail-config.php` (escluso da git e bloccato da `private/.htaccess`).

Il modello è `private/mail-config.example.php`. La password non va mai committata.

Nota: sul server Plesk è impostato `mail.force_extra_parameters = -fj.ellero@gmail.com`, che forza quella Gmail come mittente di busta su ogni `mail()`. Non è modificabile dal sito: per questo l'invio passa da SMTP.

Se SMTP non è configurato si usa `mail()` come prima. Se SMTP è configurato ma fallisce, l'errore finisce nel log PHP (`[Welora mail]`) e, salvo `fallback_mail => false`, si riprova con `mail()` per non perdere il lead.

Variabili ambiente opzionali per i destinatari:

- `CONTACT_TO`: destinatario delle richieste commerciali; fallback `commerciale@welora.it`;
- `CONTACT_SUPPORT_TO`: destinatario di supporto, privacy e sicurezza; fallback `support@welora.it`;
- `CONTACT_FROM`: mittente delle email del sito; fallback `commerciale@welora.it`. Deve coincidere con `SMTP_USER`.

Il form invia una notifica interna e, dopo l'acquisizione valida del lead, una conferma HTML responsive con fallback `text/plain`. La conferma usa la casella del team come `Reply-To`. Il fallimento della sola conferma non invalida la ricezione del lead interno.

## Struttura

- `index.html`: home con funzionalità, prezzi, calcolo del risparmio, FAQ, ricavi/CRM, servizio siti web e form di richiesta demo;
- `servizi-siti-web.html`: servizio separato di realizzazione siti da 500 € una tantum; riferimento Albergo Diffuso Socchieve (sito, La Farie, Benessere) e flussi integrabili con Welora;
- `prodotto.html`: le nove funzionalità complementari sono integrate nella tabella «Non si ferma alla prenotazione»;
- `prodotto.html`: panoramica delle funzionalità, inclusi RMS, pricing dinamico, analytics, preventivi, metasearch, recensioni, CRM, magazzino e KNX;
- `channel-manager.html`, `check-in-online.html`, `pos-tap-to-pay.html`: pagine per le ricerche principali (channel manager, check-in online e Alloggiati, POS dal telefono);
- `llms.txt`: riepilogo del prodotto per gli assistenti AI;
- `styles.css` e `blue-theme.css`: design system responsive;
- `app.js`: navigazione mobile, selettore per tipo di struttura, calcolatore ROI e invio AJAX del form. I testi stanno nell’HTML, mai riscritti via JavaScript, così motori di ricerca e assistenti AI leggono il contenuto reale;
- `contact.php`: adattatore del form demo della home, delega a `contact-general.php`;
- `contact-general.php`: gestisce anche le richieste di realizzazione siti web (`reason=website`);
- `contact-general.php`: endpoint server-side con validazione, honeypot, rate limit minimo, notifica lead e autorisposta;
- `lib/welora-mailer.php` e `lib/PHPMailer/`: invio email via SMTP autenticato con ripiego su `mail()`;
- `private/mail-config.example.php`: modello di configurazione SMTP;
- `consent.js` e `consent.css`: cookie banner, preferenze e Google Consent Mode v2;
- `favicon.svg`: favicon Welora;
- `assets/`: mockup SVG;
- `privacy.html`: informativa privacy;
- `cookies.html`: cookie policy e gestione preferenze;
- `MARKET_AND_PRICING.md`: decisioni di posizionamento, pricing, guardrail e piano di lancio.

## Note sui claim

### Check-in

Il sito non usa “check-in automatico certificato” come promessa assoluta.

Presenta invece un flusso digitale che può raccogliere dati e documenti, integrare la verifica identità, preparare gli adempimenti e tracciare il processo. Gli obblighi di identificazione applicabili restano da rispettare e il provider può prevedere un costo per check-in.

### POS da smartphone

Tap to Pay viene presentato soltanto per smartphone e provider compatibili e con i relativi costi/commissioni esterni.

### Fiscalità senza cassa fisica

Il sito comunica la gestione di documenti commerciali, corrispettivi e fatturazione elettronica e precisa che l'assenza di un registratore telematico fisico dipende dalla soluzione fiscale adottata e dalla normativa applicabile.

## Privacy, cookie e analytics

- Google Analytics 4 usa l'ID `G-PD8W376DFH`.
- Il tag viene caricato solo dopo consenso analytics.
- Consent Mode v2 parte con `analytics_storage`, `ad_storage`, `ad_user_data` e `ad_personalization` negati.
- Le funzioni pubblicitarie restano disabilitate.
- La scelta è salvata in local storage per 6 mesi ed è modificabile dal footer.
- I cookie analytics vengono configurati lato sito con scadenza massima di circa 13 mesi.

Verificare anche nella proprietà GA4 che le impostazioni di conservazione dei dati siano coerenti con l'informativa pubblicata.

## Prima della pubblicazione

1. Configurare SMTP sul server (vedi "Invio email"), poi verificare con mail-tester che il mittente di busta sia `commerciale@welora.it` e che SPF, DKIM e DMARC passino; dopo qualche settimana di invii puliti valutare DMARC `p=quarantine`.
2. Verificare che `support@welora.it` resti l'indirizzo definitivo per supporto/privacy e `commerciale@welora.it` quello per il flusso commerciale.
3. Verificare con il consulente privacy la versione pubblicata di Privacy Policy e Cookie Policy, in particolare i periodi di conservazione e i fornitori effettivamente usati.
4. Configurare la proprietà GA4 in coerenza con l'informativa e verificare Consent Mode con Tag Assistant.
5. Verificare prezzi, limiti, costi provider e condizioni commerciali definitive.
6. Verificare con test reali i provider di pagamento, identità, fiscalità e compliance che saranno dichiarati disponibili al lancio.
7. Confermare il 15 febbraio 2027 solo dopo il superamento delle stop condition del pilot.
8. Aggiungere un’immagine Open Graph (1200×630) e registrare il sito e la sitemap in Google Search Console e Bing Webmaster Tools (link canonici già presenti).
9. Verificare autorizzazioni all'uso dei marchi di integrazione prima di citarli come brand.

## Stato dei mockup

I mockup rappresentano l'esperienza di prodotto e possono includere flussi target. La landing deve evitare di confondere una funzione pianificata o dipendente da provider esterni con una funzione già attivabile in produzione.

## Guide e risorse

Sezione editoriale statica integrata nel sito, con hub `/risorse`, percorso `/academy/` e guide `/guide/`. Vedi [EDITORIAL.md](EDITORIAL.md) per routing, integrazione con welora-social e criteri di pubblicazione.

## Modalità di pagamento del canone (26/11/2026)

Listino mensile invariato; annuale anticipato con sconto 15% anche ai rinnovi, non cumulabile con l’accesso anticipato del 20% sui primi sei mesi di pagamento mensile riservato alle strutture selezionate. Costi dei provider esterni a consumo esclusi. Dettagli e prezzi in [MARKET_AND_PRICING.md](MARKET_AND_PRICING.md). Il sito presenta l’offerta; l’attivazione della fatturazione annuale e le condizioni contrattuali richiedono verifica nel prodotto.
