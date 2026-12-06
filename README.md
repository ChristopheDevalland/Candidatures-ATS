# Candidatures en CPGE ATS — automatisations

Scripts PHP qui complètent la démarche « Candidature en CPGE ATS » de
[demarche.numerique.gouv.fr](https://demarche.numerique.gouv.fr) à l'aide de son API GraphQL :

- détection des dossiers en double ;
- transfert d'un dossier refusé vers le vœu suivant du candidat, liste supplémentaire,
  diffusion à toutes les ATS après le dernier vœu ;
- tableau de bord des lycées (`tableau.php`) : dossiers, concertation, statistiques,
  exports, sauvegarde ;
- aperçu des pièces d'un dossier (`pieces.php`) et fiche de candidature en PDF.

Les sources sont dans `Requêtes API/`. L'installation, la configuration et le
fonctionnement sont décrits dans `Requêtes API/LISEZMOI.txt`.

## Configuration

La configuration réelle (`config.php`) n'est **pas** dans ce dépôt : elle contient le
jeton de l'API, le code secret du cron et le mot de passe SMTP. Copier
`Requêtes API/config.exemple.php` en `config.php`, à la racine de l'hébergement (hors du
dossier publié sur le web), puis remplir les valeurs.

Aucune donnée de candidat n'est versée : les fichiers `*.json`, `*.txt` du serveur, le
journal et les sauvegardes sont exclus par `.gitignore`.
