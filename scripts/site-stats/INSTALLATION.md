# Archive du journal d'accès de bibliogenius.org : installation sur le VPS

Chaque nuit, `archive-access-log.sh` ajoute les requêtes de la veille au fichier du mois `/var/lib/bibliogenius-stats/AAAA-MM.csv.gz`, servi derrière un mot de passe sur `https://bibliogenius.org/stats/`. Les colonnes et les limites sont décrites dans `LISEZMOI.txt`, copié à côté des CSV.

Toutes les commandes sur le VPS se lancent en root, dans une session ouverte par `make vps-ssh` depuis `bibliogenius-hub`. Les commandes « sur le Mac » se lancent depuis le dossier `bibliogenius-hub`.

## 1. Prérequis

Vérifier que `jq` est installé (version 1.6 ou plus) :

```bash
jq --version
```

S'il est absent, l'installer depuis les paquets de la distribution :

```bash
apt-get update && apt-get install -y jq
```

Vérifier que Caddy est en version 2.8 ou plus, nécessaire pour `basic_auth` et `log_skip` :

```bash
caddy version
```

Vérifier que les fichiers du journal, courant et archivés, appartiennent à `caddy` et sont lisibles par lui (propriétaire `caddy`, droit `r` pour le propriétaire) :

```bash
ls -l /var/log/caddy/
```

Vérifier le fuseau horaire du VPS, qui fixe l'heure de la ligne de cron de l'étape 6 (le script, lui, compte toujours en UTC) :

```bash
timedatectl | grep 'Time zone'
```

## 2. Dossier des CSV

Créer le dossier, réservé à l'utilisateur `caddy`, hors du dossier du site (le `rsync --delete` du déploiement du site ne peut pas l'atteindre) :

```bash
install -d -o caddy -g caddy -m 750 /var/lib/bibliogenius-stats
```

## 3. Script et LISEZMOI.txt

Sur le Mac, envoyer les deux fichiers dans `/tmp` du VPS :

```bash
scp -F ~/.ssh/bibliogenius.config scripts/site-stats/archive-access-log.sh scripts/site-stats/LISEZMOI.txt hub-vps:/tmp/
```

Installer le script, propriété de root, exécutable par tous mais modifiable par root seul (le compte `caddy` qui le lance ne peut pas le réécrire) :

```bash
install -o root -g root -m 755 /tmp/archive-access-log.sh /usr/local/bin/bibliogenius-archive-access-log
```

Poser le LISEZMOI à côté des CSV :

```bash
install -o caddy -g caddy -m 640 /tmp/LISEZMOI.txt /var/lib/bibliogenius-stats/LISEZMOI.txt
```

Supprimer les copies de `/tmp` :

```bash
rm /tmp/archive-access-log.sh /tmp/LISEZMOI.txt
```

## 4. Comptes d'accès

Chaque personne choisit son mot de passe et calcule son empreinte sur son propre poste, avec Caddy installé :

```bash
caddy hash-password --bcrypt-cost 10
```

ou, sans Caddy, avec Docker :

```bash
docker run --rm -it caddy:2 caddy hash-password --bcrypt-cost 10
```

La commande demande le mot de passe deux fois et affiche une empreinte qui commence par `$2a$`. La personne n'envoie que cette empreinte et l'identifiant qu'elle souhaite, jamais le mot de passe.

Le coût 10 (au lieu de 14 par défaut) rend chaque essai de mot de passe environ dix fois moins coûteux pour le VPS, qui fait tourner le hub sur les mêmes processeurs. En contrepartie, il faut un mot de passe long et aléatoire, par exemple quatre ou cinq mots tirés par un gestionnaire de mots de passe.

Risque connu : chaque requête vers `/stats/` qui envoie un identifiant inconnu coûte environ 0,8 s de calcul à Caddy, quel que soit le coût choisi (Caddy compare toujours avec une empreinte factice, pour ne pas révéler quels identifiants existent). Quelqu'un qui enverrait quelques requêtes par seconde saturerait le processeur du VPS, hub compris, et ces requêtes n'apparaissent pas dans le journal (`log_skip`). Caddy seul n'a pas de parade ; si le VPS est saturé sans raison visible, regarder d'abord la charge de Caddy (`top -u caddy`).

Sur le VPS, créer le fichier des comptes, lisible par `caddy` seulement :

```bash
install -o root -g caddy -m 640 /dev/null /etc/caddy/stats-users
```

L'ouvrir et y mettre une ligne par personne, sous la forme `identifiant empreinte`, séparés par un espace :

```bash
nano /etc/caddy/stats-users
```

Retirer un accès revient à supprimer sa ligne, puis à recharger Caddy (étape 5). Ce fichier n'existe que sur le VPS : il n'est jamais versionné.

Attention : tant que ce fichier manque, Caddy refuse la configuration (au redémarrage, le hub tomberait avec le site). Il doit exister avant tout rechargement, y compris après un `make vps-setup`. Vide, il est accepté mais personne n'a accès (401 pour tous).

## 5. Caddyfile

Sur le Mac, envoyer le Caddyfile seul dans `/tmp` du VPS (`make vps-setup` écraserait aussi d'autres configurations) :

```bash
scp -F ~/.ssh/bibliogenius.config Caddyfile.vps hub-vps:/tmp/Caddyfile.vps
```

Garder une copie de la configuration en service, pour revenir en arrière si besoin :

```bash
cp /etc/caddy/Caddyfile /etc/caddy/Caddyfile.bak
```

Mettre la nouvelle version en place :

```bash
install -o root -g root -m 644 /tmp/Caddyfile.vps /etc/caddy/Caddyfile
```

La valider en tant que `caddy`, l'utilisateur qui la lira au rechargement (droits du fichier des comptes compris) :

```bash
sudo -u caddy caddy validate --config /etc/caddy/Caddyfile --adapter caddyfile
```

Seulement si la commande précédente affiche `Valid configuration`, recharger Caddy :

```bash
systemctl reload caddy
```

En cas d'erreur, remettre l'ancienne version (`cp /etc/caddy/Caddyfile.bak /etc/caddy/Caddyfile`) et recharger.

## 6. Premier passage et cron

Lancer le script une première fois à la main, en tant que `caddy`, pour reprendre tout ce que le journal contient depuis le 04/12/2026 et voir tout de suite une erreur de droits (facultatif : sinon le premier passage nocturne fait la même chose) :

```bash
sudo -u caddy /usr/local/bin/bibliogenius-archive-access-log
```

Il affiche une ligne par jour traité (`2026-12-04: N row(s) added to 2026-12.csv.gz`). Le relancer aussitôt doit afficher `nothing to do`.

Ouvrir la crontab de `caddy` :

```bash
crontab -u caddy -e
```

Y ajouter cette ligne, qui lance le script chaque nuit à 03:30 heure du VPS et envoie sa sortie dans le journal système (n'importe quelle heure entre 01:00 et 23:00 UTC convient, le script traite toujours la veille en UTC) :

```
30 3 * * * /usr/local/bin/bibliogenius-archive-access-log 2>&1 | logger -t bibliogenius-stats
```

Vérifier que la ligne est enregistrée :

```bash
crontab -u caddy -l
```

## 7. Sauvegarde

Les CSV du VPS restent la copie de référence. Au-delà de 90 jours, le journal brut est effacé et ils deviennent la seule trace des visites : un double sur le Mac couvre la perte du VPS, une suppression par erreur ou un fichier abîmé.

Une fois par mois, en début de mois (le mois précédent est alors complet), sur le Mac, copier l'archive dans `~/bibliogenius-stats-backup` (dossier modifiable par `STATS_BACKUP_DIR` dans `Makefile.local`) :

```bash
make stats-backup
```

La commande affiche `updated` ou `unchanged` pour chaque fichier. Elle ne supprime jamais rien sur le Mac, et ne remplace pas une copie locale par une version du VPS abîmée ou plus courte : elle affiche alors `WARNING` et se termine en erreur, ce qui est le signal pour aller voir le fichier sur le VPS. Elle passe par la connexion SSH de `make vps-ssh`, en root, seul compte (avec `caddy`) qui peut lire `/var/lib/bibliogenius-stats/`.

Vérifier une fois que ce dossier est bien inclus dans Time Machine (la commande répond `[Excluded]` s'il ne l'est pas) :

```bash
tmutil isexcluded ~/bibliogenius-stats-backup
```

## 8. Vérifications

Sur le Mac, sans identifiants, la page doit répondre 401 :

```bash
curl -s -o /dev/null -w '%{http_code}\n' https://bibliogenius.org/stats/
```

Avec identifiants, la liste des fichiers doit s'afficher (curl demande le mot de passe) :

```bash
curl -u IDENTIFIANT https://bibliogenius.org/stats/
```

Le fichier du mois doit se télécharger par son adresse fixe et se lire :

```bash
curl -u IDENTIFIANT -o /tmp/stats.csv.gz https://bibliogenius.org/stats/2026-12.csv.gz && gzip -dc /tmp/stats.csv.gz | head
```

Le fichier repère, lui, ne doit pas être servi (réponse 404) :

```bash
curl -u IDENTIFIANT -s -o /dev/null -w '%{http_code}\n' https://bibliogenius.org/stats/.last-day
```

Les pages du site doivent répondre comme avant (200 pour chacune ; `/downloads/` n'a pas de page d'index et répond 404, on teste donc un fichier de ce dossier) :

```bash
for u in / /downloads/BiblioGenius-Linux-x64.AppImage.sha256 /.well-known/assetlinks.json /.well-known/apple-app-site-association; do curl -s -o /dev/null -w "%{http_code} $u\n" "https://bibliogenius.org$u"; done
```

Sur le VPS, aucune requête vers `/stats` ne doit apparaître dans le journal après le rechargement de l'étape 5 (les requêtes antérieures, faites avec l'ancienne configuration, y restent) : chaque ligne affichée doit être datée d'avant le rechargement.

```bash
grep '"uri":"/stats' /var/log/caddy/bibliogenius.org.access.log | jq -r '[(.ts | todate), .request.uri, .status] | @tsv'
```

Le journal doit continuer d'écrire (la dernière ligne date de quelques instants) :

```bash
tail -n 1 /var/log/caddy/bibliogenius.org.access.log | jq -r '.ts | todate'
```

Aucune IP, aucun `User-Agent` complet dans les CSV (réponse 0 pour chacune) :

```bash
gzip -dc /var/lib/bibliogenius-stats/*.csv.gz | grep -cE 'Mozilla|[0-9]+\.[0-9]+\.[0-9]+\.[0-9]+'
```

Après le prochain `make deploy` du site, les fichiers doivent toujours être là :

```bash
ls -l /var/lib/bibliogenius-stats/
```

Le lendemain matin, le passage de la nuit doit apparaître dans le journal système et le repère doit valoir la veille :

```bash
journalctl -t bibliogenius-stats --since yesterday
```

```bash
cat /var/lib/bibliogenius-stats/.last-day
```

## Dépannage

- `another run (pid N) holds .../.lock` : un passage est en cours ; s'il n'y en a pas, le verrou est repris automatiquement au passage suivant.
- `cannot read ...` : un fichier du journal n'est pas lisible par `caddy` ; corriger ses droits, aucun jour n'est marqué comme traité.
- `... is not a valid gzip file, left untouched` : le fichier du mois est abîmé ; le script s'arrête sans y toucher.
- Un jour manqué (cron arrêté, VPS éteint) est rattrapé au passage suivant, tant qu'il est encore dans le journal (90 jours, 50 Mo au plus).

Pour tester le script sur le Mac : `bash scripts/site-stats/test-archive-access-log.sh`.

# Relevé d'audience du hub (`audience.csv`) : installation sur le VPS

Chaque vendredi matin, `publish-audience.sh` fait deux choses. Il enregistre d'abord dans la base du hub les chiffres agrégés du jour (`app:audience:snapshot` : profils inscrits, vus sur 24 h, 7 j et 28 j, versions de l'app, profils listés, messageries, nouveaux profils par semaine). Il publie ensuite tous les relevés dans `/var/lib/bibliogenius-stats/audience.csv` (`app:audience:export`), au format long de l'extrait envoyé à l'analyste. Le fichier est servi par le même bloc `/stats/` que les CSV du journal, avec les mêmes comptes : rien à changer dans Caddy. Les mêmes chiffres se lisent dans le back-office du hub, menu « Audience ».

Chaque étape indique la machine. **Mac** : le terminal du Mac, dossier `bibliogenius-hub`, invite `federico@macbook-pro`. **VPS** : une session ouverte par `make vps-ssh`, en root, invite `root@bibliogenius-hub-vps`. Vérifier l'invite avant de taper.

## A. Déployer le hub

**Mac.** Déployer la version du hub qui contient le relevé. Au démarrage, le conteneur crée la table `audience_snapshot` (nouvelle table, aucune table existante n'est modifiée) :

```bash
make deploy-vps
```

**VPS.** Confirmer le nom du conteneur du hub ; la ligne attendue est `hub-prod` (le script l'utilise par défaut) :

```bash
docker ps --format '{{.Names}}' | grep hub
```

**VPS.** Vérifier que la table existe ; la commande doit afficher un tableau avec `count` à `0` :

```bash
docker exec hub-prod php bin/console dbal:run-sql "SELECT COUNT(*) FROM audience_snapshot"
```

## B. Installer le script

**Mac.** Envoyer le script dans `/tmp` du VPS :

```bash
scp -F ~/.ssh/bibliogenius.config scripts/site-stats/publish-audience.sh hub-vps:/tmp/
```

**VPS.** L'installer, propriété de root, modifiable par root seul :

```bash
install -o root -g root -m 755 /tmp/publish-audience.sh /usr/local/bin/bibliogenius-publish-audience
```

**VPS.** Supprimer la copie de `/tmp` :

```bash
rm /tmp/publish-audience.sh
```

## C. Premier passage à la main

**VPS.** Lancer le script une fois, en root. root fait le relevé et l'export dans un fichier temporaire privé, hors du dossier ; la copie dans `/var/lib/bibliogenius-stats/` se fait ensuite en tant que `caddy` (`runuser`), qui possède ce dossier : root n'y crée ni n'y modifie aucun fichier. Le fichier publié appartient à `caddy`, en `640` :

```bash
/usr/local/bin/bibliogenius-publish-audience
```

Il affiche `[OK] Audience snapshot of AAAA-MM-JJ HH:MM: 23 figure(s) recorded.` (le nombre dépend des versions de l'app vues sur 28 j : 23 lignes fixes, plus une par version), puis `audience.csv published: N row(s)`. Le relancer le même jour remplace le relevé du jour : le nombre de lignes publiées ne change pas.

**VPS.** Vérifier le fichier, ses droits et l'absence du fichier temporaire ; la liste doit montrer `audience.csv` en `-rw-r----- caddy caddy`, et aucun fichier temporaire `.audience.csv.` suivi de six caractères :

```bash
ls -la /var/lib/bibliogenius-stats/
```

## D. Cron

**VPS.** Vérifier le fuseau du VPS ; il doit afficher `Etc/UTC`, et la ligne de cron s'écrit alors directement en UTC :

```bash
timedatectl | grep 'Time zone'
```

**VPS.** Ouvrir la crontab de root (pas celle de `caddy`, qui ne peut pas lancer `docker exec`) :

```bash
crontab -e
```

**VPS.** Y ajouter cette ligne, qui lance le relevé chaque vendredi à 06:00 UTC (loin du passage de 03:30 de l'archive du journal) et envoie sa sortie dans le journal système :

```
0 6 * * 5 /usr/local/bin/bibliogenius-publish-audience 2>&1 | logger -t bibliogenius-audience
```

**VPS.** Vérifier que la ligne est enregistrée ; la commande doit l'afficher :

```bash
crontab -l | grep bibliogenius-publish-audience
```

## E. Vérifications

**Mac.** Sans identifiants, le fichier doit répondre `401` :

```bash
curl -s -o /dev/null -w '%{http_code}\n' https://bibliogenius.org/stats/audience.csv
```

**Mac.** Avec identifiants, la première ligne doit être exactement `date_debut,date_fin,granularite,source,plateforme,metrique,dimension,valeur_dimension,valeur,unite,fichier_source,note` (curl demande le mot de passe) :

```bash
curl -u IDENTIFIANT -s https://bibliogenius.org/stats/audience.csv | head -n 1
```

**Mac.** Les fichiers qui commencent par un point (dont le fichier temporaire pendant l'écriture) ne doivent jamais être servis ; on le vérifie sur le repère `.last-day`, toujours présent ; réponse attendue `404`, même authentifié :

```bash
curl -u IDENTIFIANT -s -o /dev/null -w '%{http_code}\n' https://bibliogenius.org/stats/.last-day
```

**VPS.** Recoupement avec la requête de l'annexe A, lancée à la main dans la foulée du premier passage (lecture seule). Chaque colonne porte un nom (sans nom, `dbal:run-sql` n'afficherait qu'une des colonnes `count`) :

```bash
docker exec hub-prod php bin/console dbal:run-sql "SELECT COUNT(*) AS inscrits, COUNT(*) FILTER (WHERE last_seen_at >= now() - interval '24 hours') AS vus_24h, COUNT(*) FILTER (WHERE last_seen_at >= now() - interval '7 days') AS vus_7j, COUNT(*) FILTER (WHERE last_seen_at >= now() - interval '28 days') AS vus_28j, COUNT(*) FILTER (WHERE is_listed) AS listes, COUNT(*) FILTER (WHERE is_listed AND last_seen_at >= now() - interval '28 days') AS listes_vus_28j, COUNT(*) FILTER (WHERE relay_mailbox_id IS NOT NULL) AS avec_messagerie FROM library_profiles"
```

**VPS.** Les mêmes chiffres, lus dans le fichier publié pour le relevé du jour (une ligne `métrique,valeur` par chiffre, dans l'ordre alphabétique des métriques, et non dans celui de la requête) ; chaque valeur doit être égale à celle de la requête précédente (à une unité près sur les fenêtres 24 h, 7 j et 28 j si un appareil s'est manifesté entre les deux commandes) :

```bash
grep -E "^$(date -u +%F),.*,hub_profils_(inscrits|vus_24h|vus_7j|vus_28j|listes_annuaire|listes_vus_28j|avec_messagerie),,TOTAL," /var/lib/bibliogenius-stats/audience.csv | cut -d, -f6,9
```

**Navigateur.** Le menu « Audience » du back-office (`https://hub.bibliogenius.org/admin`) doit afficher le relevé du jour.

**VPS, le samedi suivant.** Le passage du vendredi doit apparaître dans le journal système :

```bash
journalctl -t bibliogenius-audience --since '2 days ago'
```

## F. LISEZMOI.txt

**Mac.** Envoyer la nouvelle version du LISEZMOI, qui décrit `audience.csv` :

```bash
scp -F ~/.ssh/bibliogenius.config scripts/site-stats/LISEZMOI.txt hub-vps:/tmp/
```

**VPS.** La mettre en place, puis supprimer la copie :

```bash
install -o caddy -g caddy -m 640 /tmp/LISEZMOI.txt /var/lib/bibliogenius-stats/LISEZMOI.txt && rm /tmp/LISEZMOI.txt
```

## Dépannage et sauvegarde

- `ERROR: app:audience:... failed; audience.csv left untouched` : le hub n'a pas répondu (conteneur arrêté, base inaccessible) ; l'ancien `audience.csv` reste servi. Relancer le script à la main une fois le hub rétabli.
- `ERROR: another run is in progress` : un autre passage est en cours (cron et lancement à la main le même matin) ; attendre sa fin et relancer si besoin. Le verrou est libéré automatiquement à la fin du passage, même en erreur.
- `ERROR: could not write audience.csv as caddy` : la copie dans le dossier a échoué (droits du dossier, disque plein) ; l'ancien `audience.csv` reste servi.
- `ERROR: unexpected first line in the export` : la commande a écrit autre chose que le CSV (message PHP par exemple) ; lire la sortie de `docker exec hub-prod php bin/console app:audience:export | head`.
- Un vendredi manqué est perdu pour les fenêtres 24 h, 7 j et 28 j (le hub ne garde que la dernière date de passage de chaque profil) ; les nouveaux profils de la semaine, eux, sont recomptés au relevé suivant.
- Sauvegarde : `audience.csv` n'est pas copié par `make stats-backup`, et n'en a pas besoin. Il se recalcule entièrement depuis la table `audience_snapshot`, sauvegardée avec la base du hub.

# Chiffres des stores (Google Play, App Store) dans `audience.csv`

Chaque semaine, sur le Mac, `make audience-fetch` lit les chiffres de Google Play (rapports mensuels de la Play Console) et de l'App Store (API Analytics Reports) et écrit `var/audience-stores/AAAA-MM-JJ.csv` : des agrégats seulement, au format de `audience.csv`. `make audience-push` envoie ce fichier au hub par la connexion SSH (`app:audience:import`, sur l'entrée standard, sans copie sur le VPS), puis republie `audience.csv`. Aucun identifiant de store ne quitte le Mac : le compte Google reste dans `gcloud`, les références de la clé Apple dans le Trousseau, la clé `.p8` dans `~/.fastlane/`.

Les étapes 1 à 5 se font une fois ; l'étape 6 chaque semaine. **Mac** : terminal du Mac, dossier `bibliogenius-hub`, invite `federico@macbook-pro`. **VPS** : session ouverte par `make vps-ssh`, en root, invite `root@bibliogenius-hub-vps`. **Navigateur** : la console indiquée.

## 1. Clé App Store Connect de lecture

**Navigateur.** App Store Connect, « Utilisateurs et accès », onglet « Intégrations », « App Store Connect API », « Clés d'équipe », bouton « + ». Nom : `BiblioGenius audience lecture`. Accès : **Sales and Reports** (« Ventes et rapports » ; le rôle le plus restreint qui lit les rapports d'analyse, il ne peut rien modifier). Télécharger la clé : Apple ne la propose qu'une fois. Noter l'**ID de la clé** (10 caractères) et l'**ID de l'émetteur** (affiché au-dessus de la liste des clés).

**Mac.** Ranger la clé à côté de celle de fastlane, lisible par vous seul (remplacer `XXXXXXXXXX` par l'ID de la clé) :

```bash
mv ~/Downloads/AuthKey_XXXXXXXXXX.p8 ~/.fastlane/ && chmod 600 ~/.fastlane/AuthKey_XXXXXXXXXX.p8
```

**Mac.** Ranger ses trois références dans le Trousseau. Chaque commande demande la valeur deux fois (rien ne reste dans l'historique du terminal) : l'ID de la clé, puis l'ID de l'émetteur, puis le chemin complet du fichier (`/Users/federico/.fastlane/AuthKey_XXXXXXXXXX.p8`) :

```bash
security add-generic-password -s bg-asc-analytics-key-id -a audience -w
```

```bash
security add-generic-password -s bg-asc-analytics-issuer-id -a audience -w
```

```bash
security add-generic-password -s bg-asc-analytics-key-path -a audience -w
```

## 2. Demande de rapports Apple (une seule fois, clé Admin temporaire)

Apple ne produit les rapports qu'après une demande, et seul le rôle Admin peut la créer. On crée donc une clé Admin pour cette seule commande, puis on la révoque.

**Navigateur.** Même écran qu'à l'étape 1 : nouvelle clé `BiblioGenius audience demande (temporaire)`, accès **Admin**. La télécharger, noter son ID.

**Mac.** Ranger le fichier, puis ses deux références (l'ID de l'émetteur est le même qu'à l'étape 1) :

```bash
mv ~/Downloads/AuthKey_YYYYYYYYYY.p8 ~/.fastlane/ && chmod 600 ~/.fastlane/AuthKey_YYYYYYYYYY.p8
```

```bash
security add-generic-password -s bg-asc-analytics-admin-key-id -a audience -w
```

```bash
security add-generic-password -s bg-asc-analytics-admin-key-path -a audience -w
```

**Mac.** Créer les demandes : une demande continue (`ONGOING`, un rapport par jour à partir de maintenant) et une photo de l'historique (`ONE_TIME_SNAPSHOT`, tout le passé disponible, nécessaire pour recouper la semaine du 05/12/2026 ; Apple en accepte une par mois). Le Mac demande l'accès au Trousseau : « Autoriser » (pas « Toujours autoriser ») :

```bash
make audience-apple-request
```

Sortie attendue : `ONGOING: request created.`, `ONE_TIME_SNAPSHOT: request created.`, puis le rappel de révoquer la clé. Relancée, la commande affiche `a request already exists, nothing created.` pour chacune.

**Navigateur.** Révoquer la clé `BiblioGenius audience demande (temporaire)` (bouton « Révoquer » sur sa ligne).

**Mac.** Effacer ses références et son fichier :

```bash
security delete-generic-password -s bg-asc-analytics-admin-key-id && security delete-generic-password -s bg-asc-analytics-admin-key-path && rm ~/.fastlane/AuthKey_YYYYYYYYYY.p8
```

Les premiers rapports arrivent un à deux jours plus tard. Avant, `make audience-fetch` affiche `App Store: reports not available yet`. Si l'on ne lit plus les rapports pendant longtemps, Apple arrête la demande (`stoppedDueToInactivity`) : `make audience-fetch` le dit (`no active report request`), et il faut refaire cette étape.

## 3. Connexion Google (lecture seule)

**Navigateur.** Play Console, « Télécharger les rapports », « Statistiques » : bouton « Copier l'URI Cloud Storage ». Le compte Google utilisé doit avoir, dans la Play Console, l'autorisation « Afficher les informations sur les applications et télécharger les rapports groupés » pour toutes les applications.

**Mac.** Ajouter cette adresse dans `Makefile.local` (jamais dans le dépôt), à la place de l'exemple :

```
PLAY_REPORTS_BUCKET := gs://pubsite_prod_rev_0000000000000000000
```

**Mac.** Se connecter avec ce compte. Le navigateur s'ouvre ; la connexion ne demande que la lecture de Cloud Storage. Le jeton est gardé par `gcloud` (dossier `~/.config/gcloud/`), jamais par le dépôt :

```bash
make audience-login
```

Sortie attendue : `Credentials saved to file: [...application_default_credentials.json]`. À refaire quand `make audience-fetch` affiche `Google: no valid login` ou `Google: login expired`.

## 4. Hub et script de publication

**Mac.** Déployer la version du hub qui contient l'import. Au démarrage, le conteneur ajoute deux colonnes à `audience_snapshot` (`source_file`, `note`, vides pour les lignes du hub) :

```bash
make deploy-vps
```

**VPS.** Vérifier que la commande d'import existe ; la commande doit afficher l'aide de `app:audience:import` :

```bash
docker exec hub-prod php bin/console app:audience:import --help
```

**Mac.** Envoyer la nouvelle version de `publish-audience.sh` (option `--export-only`, qui republie sans refaire de relevé du hub) :

```bash
scp -F ~/.ssh/bibliogenius.config scripts/site-stats/publish-audience.sh hub-vps:/tmp/
```

**VPS.** L'installer à la place de l'ancienne, propriété de root, modifiable par root seul, puis supprimer la copie :

```bash
install -o root -g root -m 755 /tmp/publish-audience.sh /usr/local/bin/bibliogenius-publish-audience && rm /tmp/publish-audience.sh
```

La ligne de cron du vendredi ne change pas : sans option, le script fait toujours le relevé du hub puis l'export.

## 5. LISEZMOI.txt

Comme à l'étape F du relevé du hub : envoyer `scripts/site-stats/LISEZMOI.txt`, qui décrit maintenant les lignes `google_play` et `app_store`, et l'installer en `caddy:caddy 640`.

## 6. Chaque semaine (par exemple le vendredi, après le relevé du hub)

**Mac.** Lire les chiffres des deux stores :

```bash
make audience-fetch
```

Sortie attendue : `Written: var/audience-stores/AAAA-MM-JJ.csv`, puis une ligne par source, `google_play: N row(s), AAAA-MM-JJ to AAAA-MM-JJ` et `app_store: N row(s), ...`. Si des métriques des rapports ne sont rattachées à aucun code, elles sont listées sous `not mapped to a code` : rien n'est perdu, il faudra décider de leur code. Si une source échoue, la ligne `FAILED` dit pourquoi et quoi faire ; le fichier contient alors l'autre source seulement, et peut être envoyé tel quel (l'import ne touche jamais une source absente du fichier).

**Mac.** L'envoyer au hub et republier `audience.csv` :

```bash
make audience-push
```

Sortie attendue : une ligne par source (`google_play: N figure(s), AAAA-MM-JJ to AAAA-MM-JJ.`), `[OK] N figure(s) imported.`, puis `audience.csv published: N row(s)`. Pour envoyer un autre fichier : `make audience-push FILE=var/audience-stores/AAAA-MM-JJ.csv`. Renvoyer le même fichier ne crée aucun doublon : pour chaque métrique, l'import remplace les jours que le fichier couvre.

**Navigateur.** Le menu « Audience » du back-office montre une section par store, jour par jour.

## Dépannage des stores

- `Nothing imported. Line N: ...` : le hub a refusé tout le fichier (rien n'est enregistré) ; le message nomme la ligne et la raison.
- `Google: this account cannot read the reports bucket` : autorisation de la Play Console (étape 3), ou connexion faite sans la portée de lecture (refaire `make audience-login`).
- Si `make audience-login` refuse la liste des portées (certaines versions de `gcloud` exigent `cloud-platform`), lancer à la place `gcloud auth application-default login --scopes=openid,https://www.googleapis.com/auth/userinfo.email,https://www.googleapis.com/auth/cloud-platform.read-only` (lecture seule aussi pour Cloud Storage).
- `App Store: Keychain entry ... not found` : une des entrées de l'étape 1 manque ou porte un autre nom.
- `App Store: the key was refused` : clé révoquée, ou ID de clé et ID de l'émetteur inversés dans le Trousseau.
- Les jours les plus récents manquent : Google publie avec 3 à 7 jours de retard, Apple complète un jour en 2 à 5 jours. Le relevé suivant les remplace.
- Pour tester le script sur le Mac : `make audience-test`.
