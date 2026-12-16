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

Aprire `http://127.0.0.1:8080`. In locale i moduli rispondono «non riuscito»: le richieste si registrano solo in admin (vedi sotto).

Per una sola anteprima grafica resta possibile usare un server statico, ma `contact.php` non funzionerà.

## Hosting

Dall'11/12/2026 il sito si sposta sul server di produzione di Welora: contenitore Apache e PHP 8.4, rilascio automatico da `main` con i controlli «Sito» verdi. Come funziona, come si installa e come si ferma: [`docs/PRODUZIONE.md`](docs/PRODUZIONE.md). Ogni modifica passa da una PR: niente più commit diretti su `main`.

La landing può essere servita come HTML statico, ma i form richiedono un hosting con **PHP 8.1+**. GitHub Pages non esegue PHP e quindi non è adatto come hosting finale.

### Moduli e email

Dall'11/12/2026 il sito **non manda email da solo** e non ha password di posta. I moduli (contatti e demo dalla home) controllano i dati e li scrivono in **admin.welora.it** con una chiamata firmata sulla rete interna del server (`lib/welora-admin.php`, chiave `SITE_SHARED_SECRET` in `/opt/welora/config/web-admin.env`, modello `ops/web/web-admin.env.example`). Admin sceglie la casella del team (commerciale@ o support@) e tiene la richiesta (Master → Richieste dal sito). Admin Automation fa partire l'avviso al team e la conferma a chi ha scritto dalle caselle di Email Welora, dove sta la password SMTP, con nuovi tentativi se la posta non risponde. Dettagli: `docs/ADMIN_AUTOMATION.md` del repository Welora.

Se admin non risponde, il modulo chiede di scrivere direttamente a commerciale@welora.it: la richiesta non si perde in silenzio.

### Fonte delle richieste, email della demo e newsletter

- **Fonte.** `consent.js` ricorda, solo per la scheda aperta (`sessionStorage`, niente cookie), la prima pagina della visita con i soli parametri utm e il nome del sito da cui si arriva. Ai moduli (`data-lead-form`, `data-contact-form`, `data-newsletter-form`) aggiunge questi campi nascosti più la pagina del modulo. Admin li salva con la richiesta e conta le richieste di demo per fonte e per settimana (Master → Richieste dal sito).
- **Email della demo.** Il modulo della home ha una casella non spuntata per ricevere 2 email nei 7 giorni dopo la richiesta. Le parole sono le stesse di `DemoFollowupMail::CONSENT` in admin: se cambiano qui, vanno cambiate anche lì.
- **Newsletter.** `/newsletter` (iscrizione, con la spunta del consenso; parole in `lib/newsletter.php`, uguali a `NewsletterMail::CONSENT` in admin), `/newsletter/conferma?t=…` (pulsante della doppia conferma), riquadro in fondo a `/risorse` e ai post. Il sito non tiene iscritti: scrive in admin con la sua chiave.
- **Disiscrizione con un clic.** `/disiscrizione?t=…` mostra un pulsante; risponde anche al «Annulla iscrizione» dei programmi di posta (POST `List-Unsubscribe=One-Click`, RFC 8058). Vale per le email della demo e per la newsletter.
- Dettagli: `docs/ADMIN_AUTOMATION.md` e `docs/MARKETING_WELORA.md` del repository Welora.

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
- `contact-general.php`: endpoint server-side con validazione, honeypot e rate limit minimo; scrive la richiesta in admin;
- `lib/welora-admin.php`: chiamata firmata verso admin;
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

1. Dopo l'installazione della chiave del sito, verificare con mail-tester una conferma partita da admin: mittente `commerciale@welora.it`, SPF, DKIM e DMARC che passano; dopo qualche settimana di invii puliti valutare DMARC `p=quarantine`.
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

I post di Marketing Welora (scritti e approvati in admin.welora.it) escono in `/risorse` e `/risorse/{post}`: li legge `risorse.php` da admin. Vedi [docs/RISORSE.md](docs/RISORSE.md).

## Modalità di pagamento del canone (26/11/2026)

Listino mensile invariato; annuale anticipato con sconto 15% anche ai rinnovi, non cumulabile con l’accesso anticipato del 20% sui primi sei mesi di pagamento mensile riservato alle strutture selezionate. Costi dei provider esterni a consumo esclusi. Dettagli e prezzi in [MARKET_AND_PRICING.md](MARKET_AND_PRICING.md). Il sito presenta l’offerta; l’attivazione della fatturazione annuale e le condizioni contrattuali richiedono verifica nel prodotto.
