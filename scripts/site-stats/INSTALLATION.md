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
