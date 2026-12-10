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
