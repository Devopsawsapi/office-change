# Office Change : affichage des cours en agence

- **Écran** (`index.php`) : devises, prix d'achat et de vente, heure, messages. À ouvrir sur le téléviseur.
- **Administration** (`admin.php`) : cours, devises, logo et messages, historique, utilisateurs.

PHP 8.1 ou plus, avec les extensions `pdo_sqlite` et `mbstring`. Ni Composer, ni MySQL, ni internet.

## Essayer

- Windows : double-cliquez sur `demarrer-windows.bat` (PHP doit être installé et accessible dans le PATH).
- Linux ou Mac : `sh demarrer.sh`

Puis ouvrez :

- http://localhost:8080/admin.php pour créer le compte super admin et saisir les cours ;
- http://localhost:8080/ pour voir l'écran.

Au départ, les cours sont **fictifs** et l'écran l'indique en rouge jusqu'à votre première publication.

## Installer en agence

1. Installez l'application sur un PC de l'agence, avec Apache (XAMPP par exemple) ou Nginx, ou sur un hébergement PHP.
2. Faites pointer la racine du site sur le dossier `public/`. **Jamais sur le dossier du projet** : `data/` contient la base.
3. Donnez au serveur web le droit d'écrire dans `data/`.
4. Créez le compte super admin. Depuis un autre appareil que le serveur, il faut d'abord un code (voir Comptes).
5. Sur le téléviseur (ou un mini-PC branché en HDMI), ouvrez `http://ADRESSE-DU-PC/` et cliquez une fois pour le plein écran.

Sur un mini-PC Windows, pour démarrer directement en plein écran :

    chrome.exe --kiosk http://ADRESSE-DU-PC/

Les scripts `demarrer` utilisent le serveur de test de PHP : bien pour essayer, pas pour une mise en ligne.
Sur internet, utilisez HTTPS.

## Fonctionnement

- L'écran relit les cours toutes les 10 secondes. Une devise modifiée clignote quelques secondes.
- Si la connexion coupe plus d'une minute, l'écran garde les derniers cours et demande de confirmer au guichet.
- La publication est refusée si l'achat est supérieur ou égal à la vente.
- Une variation de plus de 10 % demande une confirmation (`ECART_SUSPECT` dans `public/admin.php`).
- Tous les écrans affichent les mêmes cours.

## Sauvegarde et réglages

Copiez `data/change.sqlite` : tout y est.
Le fuseau horaire est `Africa/Brazzaville` ; changez-le avec la variable d'environnement `BDC_FUSEAU`.
Pour ajouter une devise absente du catalogue, complétez `DEVISES` dans `src/devises.php` et ajoutez son drapeau SVG dans `public/assets/drapeaux/`.

Drapeaux : flag-icons (MIT). Police : Encode Sans Semi Condensed (OFL).

## Mettre en ligne (Laravel Forge ou autre VPS)

Placez la base **hors** du dossier déployé, sinon un déploiement peut l'effacer. Dans le fichier `.env` du site :

    BDC_BASE=/home/forge/office-change-data/change.sqlite

Créez d'abord ce dossier : `mkdir -p /home/forge/office-change-data`. Racine web : `/public`. Activez HTTPS.

## Comptes

- **Super admin** : tout, et lui seul crée, modifie et supprime les comptes.
- **Gérant** : cours, historique, devises, écran. **Agent** : cours et historique.

Le premier compte créé est super admin. Hors du PC du serveur, sa création est verrouillée tant que le fichier `.env`
ne contient pas un code secret d'au moins 8 caractères, à saisir sur la page :

    BDC_CODE=votre-code-secret

Mot de passe du dernier super admin perdu : videz la table `utilisateurs`, ajoutez `BDC_CODE`, puis recréez le compte.

## Température et marchés

Réglages dans « Écran ». Le serveur interroge MET Norway (température) et la Banque centrale européenne (devises),
garde les réponses et les partage entre tous les écrans. Il lui faut internet et l'extension PHP `openssl`.
Sans réponse, le bloc concerné disparaît et les cours restent affichés. La bourse est saisie à la main, avec sa date.
