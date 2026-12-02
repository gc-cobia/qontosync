# QontoSync pour Dolibarr

Module de rapprochement bancaire manuel entre Qonto et Dolibarr, fonctionnant en temps réel sans stockage de données bancaires sur des serveurs tiers.

## Descriptif fonctionnel

### Récupération en temps réel des transactions
- Sélectionnez un compte bancaire Dolibarr et une période (mois/année) pour récupérer directement les transactions Qonto via l'API Qonto.
- Testez vos configurations en toute sécurité grâce au mode Sandbox de Qonto.

### Rapprochement et lettrage
- **Suggestions automatiques** : Propose les écritures bancaires, factures clients/fournisseurs, déclarations de TVA, charges sociales, salaires et notes de frais Dolibarr correspondant au montant exact.
- **Rapprochement avancé et partiel** : Associez une transaction à plusieurs documents d'un même tiers, gérez les paiements partiels et filtrez vos documents via la recherche en temps réel.
- **Rapprochement par lot** : Sélectionnez et rapprochez plusieurs documents à la fois dans l'ordre de sélection (FIFO).
- **Liaison manuelle et déliaison** : Liez une transaction Qonto à une écriture bancaire Dolibarr existante ou annulez un rapprochement en un clic.
- **Opérations diverses** : Créez des opérations diverses (paiements divers) directement depuis une ligne de transaction Qonto.

### Relevés bancaires et multi-devise
- **Contrôle et archivage des relevés** : Comparez les soldes mensuels entre Dolibarr et Qonto, et importez directement les relevés bancaires officiels Qonto (PDF) dans la GED de Dolibarr.
- **Support multi-devise** : Rapprochez les factures en devises étrangères avec prise en charge automatique des gains et pertes de change.

### Configuration et personnalisation
- **Correspondance des modes de paiement** : Associez les types d'opérations Qonto (virement, carte, prélèvement, chèque) à vos modes de paiement Dolibarr.
- **Format personnalisé des relevés** : Définissez votre propre format de référence de relevé bancaire à l'aide de motifs de date (ex. `QONTO-{Y}-{m}`).
- **Préférences visuelles** : Personnalisez la couleur des badges pour les thèmes clair et sombre.

### Factures électroniques fournisseurs (fournisseur EInvoicing)
QontoSync déclare **Qonto** comme plateforme agréée (PDP) du module communautaire [EInvoicing](https://github.com/Dolibarr/einvoicing).
- **Réception uniquement** : les factures électroniques fournisseurs reçues par la plateforme agréée Qonto sont importées comme factures fournisseurs Dolibarr (PDF Factur-X, XML CII ou UBL). L'envoi de factures clients via Qonto n'est pas pris en charge par ce fournisseur.
- **Statuts renvoyés à Qonto** : un refus (avec un code motif AFNOR) rejette la facture sur Qonto, et « paiement transmis » / « encaissée » la marquent comme payée. « Approuvée » n'a pas d'équivalent dans l'API Qonto : le statut est seulement enregistré dans Dolibarr (avec une note), pour que l'approbation ou la validation d'une facture reçue fonctionne normalement. Les autres statuts du cycle de vie ne sont pas pris en charge.
- **Factures refusées sur Qonto** : une facture déjà refusée dans l'application Qonto au moment de son import est enregistrée comme refusée et classée abandonnée dans Dolibarr (comme un refus fait depuis Dolibarr) : elle n'entre jamais en comptabilité. La note du refus est conservée ; Qonto ne fournit pas de code motif AFNOR.
- **Configuration** : activez EInvoicing, ouvrez sa page de configuration (**Configuration > Modules > Facturation électronique**) et sélectionnez **Qonto** comme plateforme partenaire. Aucun identifiant n'est à saisir à cet endroit : le slug, la clé API et le mode sandbox Qonto restent dans la configuration de QontoSync. Les options d'import (création automatique des fournisseurs et produits, lignes libres, produit générique...) sont les réglages `EINVOICING_*` d'EInvoicing.
- **Synchronisation** : utilisez le bouton de synchronisation de la liste des documents d'EInvoicing, ou sa tâche planifiée (cron).
- **Sandbox** : Qonto ne propose pas la facturation électronique dans sa sandbox. Avec le mode sandbox activé, rien ne peut être reçu. Qonto n'a qu'un seul environnement (choisi par le mode sandbox de QontoSync), le commutateur « mode réel » d'EInvoicing n'a aucun effet sur ce fournisseur.

## Prérequis

Le module natif suivant de Dolibarr doit être activé :
- **Banques et Caisses** (`modBanque`)

Les modules suivants sont optionnels (le module vérifie s'ils sont activés avant de proposer leurs documents) :
- Module communautaire **EInvoicing**, version 1.4.0 ou supérieure (uniquement pour importer les factures électroniques fournisseurs depuis Qonto ; avec une version plus ancienne, Qonto n'est pas proposé comme plateforme)
- **Factures clients** (`modFacture`)
- **Factures fournisseurs** (`modFournisseur`)
- **Taxes, charges sociales et dividendes** (`modTax`)
- **Salaires** (`modSalaries`)
- **Notes de frais** (`modExpenseReport`)

## Droits

QontoSync est un outil comptable : ses droits sont destinés aux personnes chargées du rapprochement bancaire. **Ils ne vérifient pas les droits Dolibarr des documents qu'ils lisent ou paient** : un droit QontoSync accorde à lui seul les droits étendus ci-dessous, quels que soient les autres droits de l'utilisateur. Ne les attribuez qu'aux utilisateurs qui doivent disposer de ces droits étendus.

| Droit QontoSync | Ce qu'il permet | Droits étendus accordés (équivalent Dolibarr) |
|---|---|---|
| Rapprochement bancaire : consulter | Page de rapprochement : transactions Qonto du compte, écritures bancaires Dolibarr, et documents impayés de tous types avec leur tiers et leur reste à payer : factures clients et fournisseurs, TVA, charges sociales, **salaires (avec le nom du salarié et la période)**, notes de frais | Banque : consulter · Factures clients : consulter · Factures fournisseurs : consulter · Taxes : consulter · Salaires : tout consulter · Notes de frais : tout consulter |
| Rapprochement bancaire : lier | Crée les paiements des documents ci-dessus et leurs écritures bancaires, classe les documents payés (y compris la clôture d'un écart de change), lie une écriture bancaire existante (ses dates sont mises à jour) et rapproche les écritures avec la référence de relevé | Factures clients : émettre des paiements · Factures fournisseurs : créer · Taxes : créer · Salaires : créer/modifier · Notes de frais : payer · Banque : modifier et rapprocher |
| Rapprochement bancaire : délier | Retire le lien Qonto et le rapprochement (référence de relevé) d'une écriture bancaire du compte. Le paiement est conservé | Banque : rapprocher |
| Rapprochement bancaire : créer des paiements divers | Crée un paiement divers avec son écriture bancaire et son code comptable, le rapproche et enregistre la pièce jointe dans ses documents | Banque : modifier |
| Relevés bancaires : consulter | Page des relevés : soldes mensuels Dolibarr et Qonto, liste des relevés Qonto | Banque : consulter |
| Relevés bancaires : importer | Télécharge les relevés PDF Qonto dans les documents des relevés du compte bancaire | Banque : modifier (documents des relevés) |

Les actions s'utilisent depuis les pages : en pratique, le droit de consultation d'une page est nécessaire pour utiliser ses actions.

## Liens utiles & Ressources

Pour utiliser ce module, vous devez posséder des identifiants API Qonto. Vous pouvez les gérer sur les plateformes officielles :
- **Portail Développeur Qonto** : [https://developers.qonto.com/](https://developers.qonto.com/) (Pour créer vos clés API et votre Identifiant/Slug).
- **Documentation API** : [https://api-doc.qonto.com/](https://api-doc.qonto.com/) (Détails techniques sur les points de terminaison et le mode Sandbox).
- **Centre d'aide Qonto** : Pour toute question relative aux permissions de votre compte professionnel.

## Installation et Utilisation

1. Copiez le dossier `qontosync` dans votre répertoire `custom` de Dolibarr.
2. Activez le module dans **Accueil > Configuration > Modules/Applications**.
3. Renseignez la clé d'API et configurez les correspondances dans la configuration du module.
4. Accédez au menu **Banques/Caisses > QontoSync** pour commencer le rapprochement.

> **Mise à jour :** après avoir remplacé les fichiers, il peut être nécessaire de désactiver puis réactiver QontoSync dans **Accueil > Configuration > Modules/Applications** pour que les nouveautés de la version soient prises en compte.

## Environnement de développement

Le dépôt fournit son propre outillage de développement dans `dev/` : ni PHP système, ni base de données, ni Node, ni conteneur ne sont nécessaires, et rien n'est installé sur le système. Tout cet outillage est exclu du zip de version. Prérequis : Linux, `bash`, `python3` et `curl`. Le lab de test demande en plus une machine x86_64, car MariaDB ne publie pas d'archive Linux ARM64.

### Installation

Depuis la racine du dépôt :

```bash
dev/setup/fetch-php.sh              # PHP CLI statique dans dev/php/
dev/setup/fetch-tools.sh            # PHPStan, Biome et MariaDB dans dev/tools/ (SHA256 vérifié)
python3 dev/setup/sync-refs.py      # références locales : doc de l'API Qonto, dernières versions de Dolibarr et EInvoicing
```

### Contrôles du code

```bash
dev/checks/phpstan.sh               # analyse statique PHP (niveau 5, PHP 8.2 à 8.5)
dev/checks/biome.sh                 # lint JavaScript et CSS
dev/checks/qonto-mock.sh            # fausse API Qonto contrôlée par rapport à la documentation Qonto
```

### Lab de test

`dev/lab/up.sh` démarre un Dolibarr jetable avec EInvoicing et QontoSync activés, sur `http://127.0.0.1:8091` (identifiants `admin` / `admin`). Il fait tourner MariaDB et le serveur intégré de PHP sous l'utilisateur courant, en écoute sur 127.0.0.1 uniquement, et garde tout son état dans `dev/lab/var/`.

```bash
dev/lab/up.sh                       # démarrer (installe tout au premier lancement)
dev/lab/up.sh --reset               # réinstaller depuis zéro
dev/lab/up.sh --real-qonto          # utiliser la vraie API Qonto au lieu de la fausse
dev/lab/down.sh                     # arrêter
```

QontoSync est copié dans le lab, pas lié : relancez `dev/lab/up.sh` après chaque modification du code.

### Fausse API Qonto

Par défaut, le lab dialogue avec une fausse API Qonto (`dev/qonto-mock/`), ce qui permet d'essayer le module sans compte Qonto. Elle est déjà configurée : identifiants, comptes bancaires, fournisseurs et fournisseur EInvoicing.

- **Données** : une fausse entreprise figée avec 3 comptes bancaires, des transactions de tous types, des relevés PDF mensuels, des justificatifs et des e-factures fournisseurs (UBL et Factur-X).
- **Modes** : production et sandbox, avec les mêmes faux identifiants. La sandbox demande en plus son jeton et n'a pas de facturation électronique, comme chez Qonto.
- **Comportement** : conforme à la documentation de l'API Qonto, y compris la pagination, les filtres et les réponses d'erreur.
- **Accès** : Dolibarr passe par son réglage de proxy HTTPS, le code du module reste donc inchangé.
- **Scénarios d'erreur** : des routes font échouer les prochains appels, par exemple pour reproduire une panne de Qonto.
- **Utilisation seule** : `dev/qonto-mock/serve.sh start` la sert hors du lab, pour essayer des appels d'API avec `curl`.

Le détail de chaque outil est dans [`.agents/skills/qontosync/SKILL.md`](.agents/skills/qontosync/SKILL.md) (en anglais).

---
Développé pour Dolibarr.