# jsonbite

Le drapeau qui mange le 0.  
The flag that eats the leading zero.

```text
json_encode(['phone' => '0612345678'], JSON_NUMERIC_CHECK)
→ {"phone":612345678}

json_encode(['intl' => '+237612345678'], JSON_NUMERIC_CHECK)
→ {"intl":237612345678}

json_encode(['phone' => '0612345678'])
→ {"phone":"0612345678"}
```

`JSON_NUMERIC_CHECK` a l'air pratique : les `"id"` entre guillemets deviennent des nombres. Il convertit **toute** chaîne que PHP considère comme numérique. Le 0 de tête disparaît. Le `+` aussi. Le SMS part vers un autre numéro, le code postal `00100` devient `100`.

`jsonbite` est un scanner **sans dépendance** qui lit le PHP et montre la ligne. Il n'exécute pas le projet.

```bash
php jsonbite.php --prove
php jsonbite.php src/
```

```text
Preuve, sur ce PHP 8.3.33 :

  avec le drapeau
    "0612345678"      → 612345678
    "+237612345678"   → 237612345678
    "00100"           → 100
    "19.90"           → 19.9

  sans le drapeau
    "0612345678"      → "0612345678"
    "+237612345678"   → "+237612345678"
    "00100"           → "00100"
```

Code de sortie `1` dès qu'un finding `high` est là. Branchable en CI.

---

## Pourquoi ce bug est réel

Le drapeau est ajouté une fois, dans un helper d'API, pour qu'un client mobile reçoive `"id": 12` au lieu de `"id": "12"`. Le même helper encode le profil. Le téléphone était une chaîne pour garder le 0. Il ne l'est plus.

```php
echo json_encode([
    'id' => '1042',
    'phone' => '0612345678',
    'intl' => '+237612345678',
], JSON_NUMERIC_CHECK);

// {"id":1042,"phone":612345678,"intl":237612345678}
```

Le correctif n'est pas un autre drapeau. On caste **le** champ qui est vraiment un nombre, et on laisse le reste en chaîne :

```php
$row['id'] = (int) $row['id'];
echo json_encode($row);
// {"id":1042,"phone":"0612345678","intl":"+237612345678"}
```

`examples/fixed.php` imprime cette ligne.

| Écriture | Ce qui arrive vraiment |
| --- | --- |
| `JSON_NUMERIC_CHECK` | toute chaîne numérique devient un nombre JSON |
| `"0612345678"` | `612345678` — le 0 est perdu |
| `"+237612345678"` | `237612345678` — le + est perdu |
| `"00100"` | `100` |
| `"19.90"` | `19.9` |
| `json_encode($row, 32)` | 32 est la valeur du drapeau. Même bug, sans le nom |
| `json_encode($row, 32 \| 256)` | le bit 32 est toujours là |
| `"06 12 34 56 78"` | reste une chaîne. L'espace casse le nombre |
| `"CM-0612"` | reste une chaîne |

Passer le bit 32 sous un autre nom (`32`, `0o40`, `128 \| 32`, `flags: 32`) est le même bug. `jsonbite` le voit.

## Installation

PHP **8.1+**. Rien à `composer require`.

```bash
git clone https://github.com/Nguemoue/project2026_20261202_jsonbite.git
cd project2026_20261202_jsonbite
php jsonbite.php --self-test
php jsonbite.php --lang=fr chemin/vers/src
```

## Usage

```bash
php jsonbite.php [options] <fichier-ou-dossier>...
```

| Option | Effet |
| --- | --- |
| `--lang=fr` ou `--lang=en` | Langue des messages. Défaut : `en`, ou `fr` si `LANG` commence par `fr`. |
| `--json` | Sortie JSON pour la CI |
| `--min=high` | Seuil : `high` (défaut), `medium`, `low` |
| `--ignore=regle,regle` | Tait des règles |
| `--no-color` | Pas d'ANSI |
| `--prove` | Montre le bug sur **ce** PHP |
| `--self-test` | Joue les fixtures du dépôt |

Une ligne qui contient le commentaire `jsonbite:ignore` est sautée.

Dossiers ignorés à la marche : `vendor/`, `node_modules/`, `.git/`. Un fichier passé explicitement est lu quand même. Extensions : `.php`, `.phtml`, `.inc`.

### Règles

| Règle | Niveau | Exemple |
| --- | --- | --- |
| `numeric-check` | high | le nom `JSON_NUMERIC_CHECK` ou `\JSON_NUMERIC_CHECK` |
| `numeric-bit` | high | `json_encode(..., 32)` ou toute expression pliable dont le bit 32 est allumé |
| `numeric-dynamic` | medium | `json_encode($row, $flags)`. Passe `--min=medium` |

Ce n'est pas PHPStan.

- Un `json_encode` appelé sur un objet (`$this->json_encode`) ou une classe (`Foo::json_encode`, `Foo\json_encode`) n'est pas le `json_encode` de PHP. On se tait.
- Le mot écrit dans une chaîne ou un commentaire n'est pas un drapeau.
- Si le second argument n'est pas pliable (variable, appel, constante inconnue), c'est `medium`, pas `high`.

## Pour partager

> `JSON_NUMERIC_CHECK` mange le 0.  
> `"0612345678"` devient `612345678`. `"+237612345678"` perd son `+`.  
> Le code postal `"00100"` part en `100`.  
> Scanner sans dépendance : `php jsonbite.php src/`

## Vérifier

```bash
php jsonbite.php --self-test
php examples/fixed.php
php jsonbite.php --prove
```

Le self-test exige les nombres ci-dessus sur la machine qui le lance, les lignes de `examples/buggy.php`, le silence de `examples/safe.php`, de `examples/fixed.php` et de `jsonbite.php`, et que `examples/vendor/` ne soit pas lu.

## Licence

MIT.
