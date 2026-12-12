# Configuration

[Documentation](index.md) · [English](../configuration.md)

Ouvrez la configuration du module depuis **Accueil > Configuration > Modules/Applications**, avec l'icône de configuration de QontoSync. Elle comporte trois onglets.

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

Deuxième onglet, **Comptes bancaires**. Il liste les comptes bancaires de l'organisation Qonto (comptes Qonto et comptes externes connectés à Qonto) et le compte bancaire Dolibarr lié à chacun. Seuls les comptes liés sont proposés sur les pages de rapprochement et des relevés.

- La liaison se fait uniquement par l'IBAN : si un compte bancaire Dolibarr n'est pas lié, corrigez son IBAN (**Banques/Caisses > le compte > Modifier**), puis cliquez sur **Synchroniser avec Qonto**. Un compte Qonto n'est lié que si un seul compte bancaire Dolibarr pas encore lié a son IBAN.
- À la première visite, tant qu'aucun compte n'est lié, chaque compte Qonto est lié automatiquement au compte bancaire Dolibarr qui a le même IBAN (espaces et casse ignorés).
- **Synchroniser avec Qonto** : lie à nouveau d'après l'IBAN les comptes Qonto pas encore liés. S'il reste des comptes Qonto sans compte bancaire Dolibarr, une fenêtre les liste, avec une référence (12 caractères au plus, unique) et un libellé (50 caractères au plus, unique) à vérifier. Aucun n'est coché par défaut : ne cochez pas un compte qui existe déjà dans Dolibarr, corrigez plutôt son IBAN. Ceux qui sont cochés sont créés et liés : solde initial de 0 au 1er janvier de l'année en cours, devise, IBAN (sauf s'il est masqué pendant la vérification de l'organisation), BIC et statut du compte Qonto (un compte Qonto clôturé donne un compte bancaire clôturé), nom de banque Qonto (vide pour un compte externe), domiciliation de Qonto (`Qonto SA, 6 impasse Bonne Nouvelle, 75010 Paris, France`), son département (Paris, 75, pour un compte bancaire en France) et son site web (`https://qonto.com/`), aucun des trois pour un compte externe, pays de l'IBAN, et l'organisation comme propriétaire (sa raison sociale, son adresse et son pays). Quand le code comptable des comptes bancaires est obligatoire (`MAIN_BANK_ACCOUNTANCY_CODE_ALWAYS_REQUIRED`), les comptes ne peuvent pas être créés d'ici : créez-les depuis **Banques/Caisses > Nouveau compte**.
  La même fenêtre liste les valeurs des comptes bancaires liés qui diffèrent de Qonto : libellé, IBAN, BIC, devise, statut (un compte bancaire est clôturé ou rouvert pour suivre Qonto), domiciliation, département et site web, et nom, adresse et pays du propriétaire du compte. Celles qui sont cochées prennent la valeur de Qonto. L'API Qonto ne fournit ni la domiciliation, ni son département, ni le site web : ce sont ceux de Qonto inscrits dans le module, les mêmes qu'à la création, et ils ne sont jamais proposés pour un compte externe. Le département n'est proposé que pour un compte bancaire dont le pays est la France. Le propriétaire est l'organisation : sa raison sociale, son adresse légale et son pays légal. Qonto donne l'adresse en un seul texte, qui va donc dans l'adresse du propriétaire ; le code postal et la ville du propriétaire restent tels quels. Le libellé prend le nom du compte Qonto, précédé de `Qonto` (sauf pour un compte externe ou un nom qui commence déjà par Qonto) et coupé à 50 caractères, comme le libellé proposé à la création d'un compte bancaire ; décochez-le pour garder un libellé choisi dans Dolibarr. Un compte bancaire n'est pas mis à jour quand un autre compte bancaire porte déjà ce libellé. Un IBAN masqué par Qonto ou un BIC vide n'est jamais proposé.
  À chaque synchronisation, le RIB Qonto de chaque compte bancaire lié est aussi enregistré, sans autre action, en PDF nommé `RIB-Qonto-<réf>.pdf` dans l'onglet **Fichiers joints** du compte (dans la langue de l'organisation), en remplaçant le précédent. Un compte bancaire créé depuis la fenêtre le reçoit aussi. Qonto ne le fournit que pour un compte Qonto actif (non externe) d'une organisation dont la vérification est terminée : les autres comptes sont ignorés.
- **Délier** : un compte bancaire Dolibarr lié à un compte Qonto que l'organisation ne renvoie plus est listé sous le tableau ; ce bouton supprime sa liaison.

Sur la fiche d'un compte bancaire lié (**Banques/Caisses > le compte**), la ligne **QontoSync** affiche un badge **Compte Qonto**, avec l'identifiant du compte Qonto en info-bulle ; la liaison ne se gère que dans l'onglet **Comptes bancaires** de la configuration. Pour les utilisateurs autorisés à configurer les comptes bancaires (droit Dolibarr **Configurer des comptes financiers**), le bouton **Mettre à jour depuis Qonto** d'un compte bancaire lié liste ses valeurs qui diffèrent de Qonto, comme **Synchroniser avec Qonto**, et remplace celles qui sont cochées. Comme la synchronisation, il enregistre d'abord le RIB Qonto du compte dans ses fichiers joints, en remplaçant le précédent.

Les transactions et les relevés sont ceux du compte Qonto lié, quel que soit l'IBAN du compte bancaire Dolibarr.

Après une mise à jour des fichiers du module, désactivez puis réactivez QontoSync (**Accueil > Configuration > Modules/Applications**) : cela crée le champ qui enregistre la liaison. L'onglet le signale tant que ce champ est absent.

## Réglages du rapprochement

Troisième onglet, **Rapprochement**.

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
