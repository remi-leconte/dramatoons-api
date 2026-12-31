---
paths:
  - "migrations/**"
  - "src/Entity/**"
  - "src/State/**"
  - "src/Command/**"
  - "src/Repository/**"
  - "src/Security/**"
  - "src/Service/**"
  - "src/EventListener/**"
  - "src/Scheduler/**"
  - "config/packages/cache.yaml"
  - "config/packages/doctrine.yaml"
  - "config/packages/framework.yaml"
  - "config/packages/gesdinet_jwt_refresh_token.yaml"
  - "config/packages/rate_limiter.yaml"
  - "config/packages/vich_uploader.yaml"
---
# Migrations et changements de données

Règle : on doit toujours pouvoir remettre la version précédente de l'API sans perdre ce que les lecteurs ont saisi. Un retour arrière redéploie l'ancienne image sans défaire les migrations : l'ancien code tourne donc sur le schéma et les données de la nouvelle version. La règle vaut pour tout ce qui est enregistré : base, couvertures, Redis. Pourquoi ce choix : fiche [0008](https://github.com/remi-leconte/dramatoons-workspace/blob/main/docs/decisions/0008-retour-a-la-version-precedente.md) du workspace.

« L'ancien code » est à la fois :
- celui de la version en production (`main`), que la release remplace d'un coup avec toutes ses migrations : ce que ce code utilise ne se retire que dans une release suivante, jamais par un second ticket de la même release ;
- celui de la fusion juste avant dans la release, sur lequel on remet la recette : une table ou une colonne ajoutée dans cette même release ne se supprime ni ne se renomme dans la fusion qui cesse de s'en servir (défini plus bas), mais au plus tôt dans une fusion suivante de cette release ;
- pour un hotfix qui change des données, aussi celui de la release en cours de développement, que la recette reprend ensuite : il tourne sur la base du hotfix jusqu'à ce que `main` soit fusionnée dans cette release.

La façon de respecter la règle se décide dans la discussion du ticket ; un changement tient en une seule version ou s'étale sur plusieurs selon la règle générale « Un ancien fonctionnement est retiré » du [`CLAUDE.md` du workspace](https://github.com/remi-leconte/dramatoons-workspace/blob/main/CLAUDE.md). Pièges connus, à vérifier pour chaque changement de données (la règle s'applique aussi à un cas absent de cette liste) :
- **L'ancien code peut encore écrire** : une colonne ajoutée est nullable ou a une valeur par défaut en base (`options: ['default' => …]`), sinon ses `INSERT` échouent ; une contrainte ajoutée ne refuse pas ce qu'il enregistre normalement.
- **L'ancien code peut encore supprimer** : la clé étrangère d'une nouvelle table ou colonne vers une table existante a un `onDelete` en base (`CASCADE` ou `SET NULL`). L'ancien code ignore une cascade de l'ORM (`cascade: ['remove']`) : sans `onDelete`, supprimer un compte, un webtoon ou un suivi échouerait.
- **L'ancien code peut encore lire** : Doctrine lit et écrit toute colonne mappée. Une table ou une colonne que l'ancien code mappe n'est donc ni supprimée, ni renommée, et une telle colonne ne reçoit aucune valeur qu'il ne sait pas lire (`NULL` dans une propriété non nullable, nouvel état, autre format).
- **L'ancien code retrouve les saisies** faites avec la nouvelle version : si une donnée change de place ou de format, le nouveau code continue de remplir l'ancienne colonne.
- **La version corrigée, livrée après un retour arrière, reprend ce qui a été saisi entre-temps** avec l'ancien code : la migration de reprise, déjà jouée, ne se rejoue pas ; il en faut une nouvelle.
- **Effacement voulu** (doublons, sessions à couper) : le ticket fonctionnel l'annonce, et l'ancien code fonctionne toujours ensuite.
- **Couvertures** : l'ancien code trouve encore un fichier envoyé là où il le cherche.
- **Redis** : l'ancien et le nouveau code partagent le même cache. Une entrée dont le format change prend une nouvelle clé, pour qu'aucun des deux ne lise celle de l'autre ; si ses étiquettes changent, le nouveau code vide encore les anciennes, sinon l'ancien code retrouverait un listing périmé.

Cesser de se servir d'une colonne, c'est retirer sa propriété de l'entité en gardant la colonne en base, avec une valeur par défaut (`NULL` compris) que l'ancien code sait lire. Tant que la colonne n'est pas supprimée, `doctrine:migrations:diff` génère son `DROP` dans chaque nouvelle migration, quel que soit le ticket : relire toute migration générée et en retirer ce qui touche à ce que l'ancien code utilise encore. Une table gardée pour l'ancien code s'exclut de cette comparaison par l'option `schema_filter` de `doctrine.dbal` (`config/packages/doctrine.yaml`), à retirer avec la migration qui supprime la table.

Une migration déjà passée en recette ne se modifie plus : on la corrige par une nouvelle migration.
