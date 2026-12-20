---
paths:
  - "src/Entity/WebtoonUser.php"
  - "src/Entity/WebtoonTitle.php"
  - "tests/Api/FiltresTest.php"
---

# Filtres de relation

Filtres de relation (`reader`, `webtoon` de `/webtoon_users` et `/webtoon_titles`, `IriFilter`) : seule une IRI est acceptée (`/users/12`) ; un id seul, une valeur vide ou un texte ne trouvent rien, alors que les autres filtres ignorent une valeur vide.
