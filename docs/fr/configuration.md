# Configuration

[Documentation](index.md) · [English](../configuration.md)

Ouvrez la configuration du module depuis **Accueil > Configuration > Modules/Applications**, avec l'icône de configuration de QontoSync. Elle comporte deux onglets.

## Connexion à l'API

Premier onglet, **Configuration de QontoSync** :

| Réglage | Valeur |
|---|---|
| **Identifiant Qonto (Slug)** | L'identifiant de votre organisation Qonto (voir [Identifiants API Qonto](installation.md#identifiants-api-qonto)). |
| **Clé API Qonto (Secret Key)** | La clé secrète de l'organisation. Dolibarr la stocke chiffrée. |
| **Mode Bac à sable (Sandbox)** | Se connecte à la sandbox Qonto au lieu de vos vrais comptes. |
| **Jeton Sandbox (Staging Token)** | Nécessaire en mode sandbox uniquement, fourni par le portail développeur Qonto. |

Cliquez sur **Enregistrer**, puis sur **Test** : le message « Connexion réussie à l'API Qonto. » confirme les identifiants.

Qonto ne propose pas la facturation électronique dans sa sandbox : avec le mode sandbox activé, aucune [facture électronique fournisseur](einvoicing.md) ne peut être reçue.

## Relier un compte bancaire Dolibarr à Qonto

Il n'y a aucune correspondance de comptes à configurer : QontoSync retrouve le compte Qonto d'un compte bancaire Dolibarr **grâce à son IBAN**. Vérifiez que l'IBAN de chaque compte bancaire Dolibarr utilisé avec QontoSync (**Banques/Caisses > le compte > Modifier**) est exactement celui du compte Qonto. Les espaces sont ignorés.

## Réglages du rapprochement

Second onglet, **Rapprochement**.

### Correspondances types de paiements

Le mode de paiement Dolibarr donné aux paiements créés depuis une transaction Qonto, selon son type :

- **Mode de paiement pour les Virements (reçus / émis)**
- **Mode de paiement pour les Cartes bancaires**
- **Mode de paiement pour les Prélèvements**
- **Mode de paiement pour les Chèques**

### Format des relevés bancaires

**Masque de formatage libre** : la référence de relevé inscrite sur les écritures bancaires rapprochées, et utilisée comme nom des relevés PDF Qonto importés. Tout ce qui est entre `{}` est un format de la fonction PHP [`date()`](https://www.php.net/manual/fr/datetime.format.php) appliqué à la date de la transaction (ou au mois du relevé) :

| Masque | Référence pour mars 2026 |
|---|---|
| `{Y}-{m}` (par défaut) | `2026-03` |
| `QONTO-{Y}-{m}` | `QONTO-2026-03` |
| `{Ym}` | `202603` |
| `RELEVE-{Y}` | `RELEVE-2026` |

Quand le masque donne la même référence à plusieurs mois (il ne contient pas le mois ou l'année), leurs relevés PDF sont enregistrés dans le même relevé du compte bancaire, et le mois ou l'année qui manque est ajouté au nom du fichier, par exemple `RELEVE-2026/RELEVE-2026-03.pdf`.

Si une règle de nommage des relevés est définie dans Dolibarr (`BANK_STATEMENT_REGEX_RULE`), un avertissement s'affiche quand le masque ne la respecte pas.

Changer le masque ne renomme ni les références déjà inscrites, ni les relevés déjà importés. Choisissez-le avant de commencer.

### Correspondances des documents

- **Tolérance de date pour le rapprochement** (7 par défaut) : nombre de jours avant et après la transaction Qonto dans lesquels une écriture bancaire Dolibarr existante du même montant est proposée.
- **Historique maximum des factures (en mois)** (24 par défaut) : jusqu'où remonte la recherche des documents impayés. Une valeur élevée peut ralentir la page de rapprochement.

### Paramètres d'affichage

**Couleur du badge de référence**, pour les thèmes clair et sombre : la couleur du badge qui affiche la référence Qonto d'une transaction sur la page de rapprochement.
