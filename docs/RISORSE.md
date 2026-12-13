# /risorse: i post di Marketing Welora sul sito

Tappa 4 di Marketing Welora (`docs/MARKETING_WELORA.md` di jellero/welora, «Pagina pubblica»). I post si scrivono, si rivedono e si approvano in admin.welora.it → Marketing Welora. Il sito li mostra **in sola lettura**: non ha un archivio suo e non scrive niente.

## Cosa vede chi visita

- **`/risorse`**: in alto «Ultime uscite», con l'ultimo post in grande e i tre precedenti. Sotto c'è «Tutti i post», con i filtri per tema (link semplici, senza script). Più in basso restano i tre percorsi di oggi: manuale, Academy e guide. Se non ci sono post, o se admin non risponde e non c'è una copia in cache, la pagina è quella fissa di oggi (`risorse.html`).
- **`/risorse/{post}`** mostra:
  - titolo, descrizione, data e tempo di lettura;
  - copertina e video (vedi «Due video» sotto);
  - testo, fonti con link e data della verifica;
  - link alla voce del manuale (`/manuale/#voce`; se la voce non c'è, l'indice);
  - link per condividere su Facebook, WhatsApp, LinkedIn e X;
  - «Guarda su YouTube», quando in admin qualcuno ha incollato il link dello Short pubblicato (`youtube_url`, sempre `https://www.youtube.com/watch?v=…`). È un link semplice: nessun iframe di YouTube;
  - altri post dello stesso tema.
- **Due video:** se admin manda anche il video orizzontale (`video_wide`), la pagina ha due `<video>`: il verticale si vede sul telefono, l'orizzontale sugli schermi larghi (almeno 768 px e in orizzontale; regole in `editorial.css`). Tutti e due hanno `preload="none"`, così il telefono non scarica il video che non vede. Copertina del verticale: `cover_reel` (1080×1920) se c'è, altrimenti `cover`; dell'orizzontale: `cover_youtube` (1280×720) se c'è, altrimenti `cover`. Con il solo video verticale la pagina resta com'era.
- **Video:** è un `<video>` servito dal sito, senza iframe di YouTube e senza richieste ai social prima del clic: privacy e cookie non cambiano (`EDITORIAL.md`). Il sito accetta le richieste a pezzi (Range), quindi il video funziona anche su Safari e iPhone.
- **Per Google e i social** ogni post ha nell'intestazione:
  - title, description, canonical su `https://www.welora.it/risorse/{post}`;
  - `og:type article`, `og:image` (la copertina 1200×630), `og:video`, `article:published_time`, `twitter:card summary_large_image`;
  - JSON-LD `BreadcrumbList` e `Article`; con il video, `Article.video` è un `VideoObject` con durata, miniatura e `contentUrl`.
- **`/sitemap.xml`**: le pagine fisse più un indirizzo per ogni post uscito, con la data dell'ultima modifica.
- Un post non ancora uscito, ritirato o sconosciuto risponde **404** (`noindex`).

## Da dove arrivano i dati

`lib/risorse.php` legge `GET /internal/admin/v1/site/posts` da admin. La chiamata è firmata con la chiave del sito (`SITE_SHARED_SECRET`, la stessa dei moduli, `lib/welora-admin.php`) e passa dalla rete interna (`http://nginx:80`, `Host: admin.welora.it`).

- **Cache:** il feed resta in `/var/cache/welora-web/feed.json` al massimo 5 minuti, e comunque solo fino all'uscita del post successivo (`next_release_at`). Così un post compare all'ora programmata, insieme ai social. Se admin non risponde resta la copia di prima e si riprova dopo un minuto. Anche dalla copia, un post si mostra solo dopo la sua ora.
- **Formati nel feed** (`media`, ogni chiave può mancare o essere null; un feed vecchio senza le chiavi nuove funziona uguale):
  - `cover` 1200×630 → `/risorse/{post}/copertina.jpg|png` (anche `og:image`);
  - `video` 9:16 → `video.mp4`; `video_wide` 16:9 → `video-orizzontale.mp4`;
  - `cover_reel` 1080×1920 → `copertina-verticale.jpg|png`; `cover_youtube` 1280×720 → `copertina-larga.jpg|png`;
  - `cover_feed` 1080×1350 serve solo ai social: il sito non lo usa.
- **Copertine e video:** si scaricano da admin la prima volta che qualcuno li chiede (`GET …/site/posts/{id}/{formato}`) e restano in `/var/cache/welora-web/media/`. La cartella ha un tetto di 500 MB (`WEB_CACHE_MAX_MB`, minimo 50): oltre si tolgono prima i file usati meno di recente, che si riscaricano alla visita dopo. Si controlla la dimensione e il limite è di 20 MB. Quando in admin si approva una coppia nuova, la versione cambia e la vecchia si cancella. Il browser li tiene un giorno.
- **Testo:** è testo semplice. Una riga vuota separa i paragrafi, `## ` all'inizio della riga fa un sottotitolo, `- ` un punto di un elenco. Gli indirizzi `https://` diventano link. Tutto il resto si mostra com'è: nessun HTML del post arriva nella pagina.

## Prima l'anteprima, poi www

- Su **anteprima.welora.it** i post si vedono subito. Caddy manda `X-Forwarded-Host: anteprima.welora.it` e lo sovrascrive sempre, quindi da fuori non si può fingere.
- Su **www** `/risorse` resta la pagina fissa e gli indirizzi dei post rispondono 404 finché il super admin, dopo la prova, non scrive `WEB_POSTS_ON_WWW=1` in `/opt/welora/config/web-admin.env` e non riavvia il contenitore (`docker compose -f /opt/welora/web/current/ops/web/compose.yml up -d`). **Prima di accendere www, ritira in admin i post di prova.**
- Per spegnere: togliere la riga e riavviare.

## Installazione (una volta, con il via del super admin)

1. Cartella della cache: `install -d -o 33 -g 33 -m 700 /opt/welora/web-cache`. Senza questa cartella il sito usa `/tmp` del contenitore, che sta in memoria: per la prova basta, per i video veri no. **È un cambio di produzione:** la cartella nuova compare al primo rilascio, quindi la PR si unisce solo con il sì del super admin.
2. La chiave del sito è già quella dei moduli (`docs/PRODUZIONE.md`, «Installazione», passo 2). Il feed risponde solo quando admin ha `SITE_SHARED_SECRET` e la rotta (jellero/welora, PR del feed).
3. Il rilascio automatico porta i file. `compose.yml` cambia (volume della cache), quindi al primo rilascio il contenitore si ricrea da solo.

## Prove

- `tests/risorse-check.php` (CI «Sito», PHP e link): usa un feed finto e controlla cache, post futuri e ritirati, testo escapato, fonti, og, JSON-LD, i due video con le loro copertine, il feed vecchio senza formati nuovi, filtro per tema e sitemap.
- `tests/check-site.sh`: nel contenitore vero, senza admin, `/risorse` resta la pagina fissa e i post rispondono 404, su www e sull'anteprima.
- La pagina di prova con post finti, cioè l'elenco e la pagina di un post con og e JSON-LD, è un artifact privato del super admin. Non sta sul server.
