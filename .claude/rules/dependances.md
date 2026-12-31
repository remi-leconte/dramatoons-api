---
paths:
  - "composer.json"
  - "composer.lock"
---

# Dépendances

Une faille donnée par `composer audit`, qu'un ticket a étudiée sans pouvoir la corriger, s'inscrit dans `composer.json`, sous `config` ([documentation](https://getcomposer.org/doc/06-config.md#policy)), avec la raison de l'attente et le ticket qui l'a étudiée :

```json
"policy": {
    "advisories": {
        "ignore-id": {
            "PKSA-xxxx-xxxx-xxxx": "Aucune version corrigée compatible (remi-leconte/dramatoons-workspace#<n>)"
        }
    }
}
```

- Lancer ensuite `composer update --lock` : sans lui, `composer validate` échoue dans la CI.
- Ne pas utiliser `ignore`, qui vise un paquet entier : ses prochaines failles passeraient inaperçues.
- L'inscription permet aussi à `composer update` de garder la version touchée, qu'il refuse sinon.
- Le ticket qui corrige la faille retire l'inscription, puis relance `composer update --lock`.
