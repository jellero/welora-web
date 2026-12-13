# Il sito sul server di produzione

Deciso dal super admin l'11/12/2026: www.welora.it lascia l'hosting Aruba/Plesk e gira sul server di produzione di Welora (217.61.57.146), con rilascio automatico come Welora.

## Come è fatto

```text
Internet ─▶ Caddy (welora-edge, certificati)  ─▶ welora-web (Apache + PHP 8.4)
            www.welora.it, welora.it → www,         /srv/web/current → releases/<commit>
            anteprima.welora.it                     (sola lettura)
```

- **Caddy** è l'ingresso di tutto il server. I blocchi del sito sono nel repository `jellero/welora`, in `ops/edge/Caddyfile`.
- **Contenitore** `welora-web`: `ops/web/` (immagine `php:8.4-apache`, `mod_rewrite` per le regole di `.htaccess`, `remoteip` per l'indirizzo vero dei visitatori). Il sito è montato in sola lettura da `/opt/welora/web`, con 256 MB di memoria e 1 CPU al massimo.
- **Cartelle sul server:**
  - `/opt/welora/web/repo.git`: copia del solo `main` di GitHub;
  - `/opt/welora/web/releases/<commit>`: le ultime 5 versioni;
  - `/opt/welora/web/current`: il collegamento alla versione pubblicata.
- **File nascosti:** cartelle del repository (`ops`, `tests`, `private`, `.github`) e file `.md`, `.sh`, `.yml`, `.log` e `.sqlite` rispondono 404 o 403.

## Rilascio automatico

Ogni modifica passa da una PR. I controlli «Sito» (`.github/workflows/sito.yml`) sono:
- sintassi PHP;
- link interni (`tests/check-links.php`);
- il contenitore vero con tutte le pagine, i rimandi, i file nascosti e i moduli (`tests/check-site.sh`);
- il rilascio dall'inizio alla fine, compreso il ritorno indietro (`tests/check-release.sh`).

Con i controlli verdi la PR si unisce a `main`.

Il timer `welora-web-release` (ogni 5 minuti, script `ops/web/web-release.sh` installato come `/usr/local/sbin/welora-web-release`) fa questo:

1. scarica `main`; se è uguale alla versione pubblicata non fa niente;
2. aspetta che i controlli di GitHub su quel commit siano finiti e verdi;
3. vuole un avanzamento diretto della versione pubblicata;
4. mette la nuova versione in `releases/` e sposta `current`. Il sito è montato in sola lettura, quindi per pagine, CSS e PHP non serve altro: Docker lavora solo se cambia `ops/web` (il contenitore) o se il contenitore non gira. Un rilascio di sole pagine dura pochi secondi e non interrompe le visite;
5. prova `/`, `/risorse`, `/prodotto`, `/contatti`, `/privacy`, `/academy/`, `/guide/` e `/manuale/`: se una non risponde 200, torna da solo alla versione di prima e non ritenta più quel commit.

| Esito | Significato |
| --- | --- |
| `WEB_RELEASE_UP_TO_DATE` | già pubblicata l'ultima versione |
| `WEB_RELEASE_WAITING_CHECKS` | controlli di GitHub non ancora finiti |
| `WEB_RELEASE_CHECKS_RED` | controlli rossi: non esce |
| `WEB_RELEASE_OK` / `WEB_RELEASE_FAILED` | pubblicata / fallita e tornata indietro |
| `WEB_RELEASE_FAILED_BEFORE` | commit già fallito: serve un `main` più nuovo |
| `WEB_RELEASE_NOT_FAST_FORWARD` | la versione pubblicata non è un antenato di `main` |
| `WEB_RELEASE_BUSY` / `WEB_RELEASE_DISABLED` | un giro è già in corso / spento con il file |

Ultimo esito: `/var/lib/welora-web-release/last.json` e `journalctl -u welora-web-release -n 20`.

**Fermare:** `touch /etc/welora/web-release.disabled`. **Riprendere:** `rm /etc/welora/web-release.disabled`.

**Tornare indietro a mano:** `ln -sfn releases/<commit> /opt/welora/web/current`.

## Installazione (una volta, come root, con il via del super admin)

1. Prima versione e contenitore:
   ```bash
   mkdir -p /opt/welora/web /etc/welora
   git clone --bare --single-branch --branch main https://github.com/jellero/welora-web.git /opt/welora/web/repo.git
   install -m 755 <(git --git-dir=/opt/welora/web/repo.git show main:ops/web/web-release.sh) /usr/local/sbin/welora-web-release
   git --git-dir=/opt/welora/web/repo.git show main:ops/web/welora-web-release.service > /etc/systemd/system/welora-web-release.service
   git --git-dir=/opt/welora/web/repo.git show main:ops/web/welora-web-release.timer > /etc/systemd/system/welora-web-release.timer
   systemctl daemon-reload
   systemctl start welora-web-release.service; journalctl -u welora-web-release -n 5   # atteso WEB_RELEASE_OK
   systemctl enable --now welora-web-release.timer
   ```
2. **Chiave del sito verso admin** (la inserisce il super admin): copiare `ops/web/web-admin.env.example` in `/opt/welora/config/web-admin.env`, `chmod 600`, scrivere `SITE_SHARED_SECRET` (uguale a quella nell'ambiente di Welora), poi `docker compose -f /opt/welora/web/current/ops/web/compose.yml up -d`. Il sito non ha password di posta: le email partono da admin (`docs/ADMIN_AUTOMATION.md` di jellero/welora).
   Per `/risorse` (docs/RISORSE.md) serve anche la cartella della cache: `install -d -o 33 -g 33 -m 700 /opt/welora/web-cache`. I post si vedono subito su anteprima; su www solo dopo `WEB_POSTS_ON_WWW=1` nello stesso file.
3. **Caddy:** copia di sicurezza di `/opt/welora/edge/Caddyfile`, copia del `ops/edge/Caddyfile` di `jellero/welora` (versione su `main`), poi `docker compose up -d --build` in `/opt/welora/edge`.
4. **Anteprima:** il super admin crea il record A `anteprima.welora.it → 217.61.57.146` e prova il sito da `https://anteprima.welora.it`: tutte le pagine e un modulo contatti con invio vero.
5. **Cambio DNS** (super admin): solo i record A di `welora.it` e `www.welora.it` verso 217.61.57.146. **MX, SPF, DKIM e gli altri record della posta non si toccano.** Dopo il cambio: `docker compose restart caddy` in `/opt/welora/edge`, così il certificato si chiede subito.
6. Dopo una settimana senza problemi si spegne il sito su Aruba.

Lo script di rilascio si aggiorna a mano, ripetendo la riga `install` del passo 1, quando cambia `ops/web/web-release.sh`.

## Cosa non c'è più

- Il percorso Plesk `/var/www/vhosts/welora.it/`, `welora-mail-config.php`, PHPMailer e la password SMTP: dall'11/12/2026 i moduli scrivono in admin e la posta parte dalle caselle di Email Welora.
- Il backoffice editoriale SQLite (`editorial-*.php`) resta nel codice ma è spento, perché la sua configurazione non c'è. Sarà sostituito dal Marketing in admin.welora.it (tappe 2 e 3). `/risorse` e `/sitemap.xml` li fa già `risorse.php` con i post di admin (docs/RISORSE.md).
