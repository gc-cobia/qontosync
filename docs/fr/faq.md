# FAQ

[Documentation](index.md) · [English](../faq.md)

## Configuration

### Le test de connexion échoue

« Impossible de se connecter à l'API Qonto » signifie que Qonto a refusé les identifiants ou n'a pas pu être joint. Vérifiez que :

- l'**identifiant** (slug) et la **clé secrète** viennent de la même organisation Qonto (voir [Identifiants API Qonto](installation.md#identifiants-api-qonto)) ;
- le **mode sandbox** correspond aux identifiants : une organisation sandbox demande le mode sandbox et son jeton, de vrais identifiants demandent le mode sandbox désactivé ;
- le serveur Dolibarr peut accéder à Internet (réglages de proxy de Dolibarr, pare-feu).

Le détail de l'erreur se trouve dans le journal de Dolibarr (module **Journaux et traces de Debug**).

### Une nouvelle version ne semble pas prise en compte

Après avoir remplacé les fichiers, désactivez puis réactivez QontoSync dans **Accueil > Configuration > Modules/Applications**. Les réglages sont conservés.

## Rapprochement

### Aucune transaction n'est trouvée pour une période

- Vérifiez que l'IBAN du compte bancaire Dolibarr est exactement celui du compte Qonto (voir [Configuration](configuration.md#relier-un-compte-bancaire-dolibarr-à-qonto)).
- Seules les transactions **réglées** dans le mois sont listées : un paiement par carte en attente apparaît une fois que Qonto l'a réglé.
- Vérifiez que le mode sandbox est bien celui attendu : en sandbox, les transactions sont celles de l'organisation sandbox.

### Une facture attendue n'est pas proposée

La liste déroulante ne propose que les éléments d'**exactement** le même montant. La facture n'est pas proposée si :

- elle est partiellement payée, ou payée avec d'autres factures en un seul virement : utilisez la [recherche avancée](reconciliation.md#recherche-avancée) ;
- elle est plus ancienne que l'[historique maximum](configuration.md#correspondances-des-documents) (24 mois par défaut) ;
- elle n'est pas validée, ou déjà classée payée ;
- le module de son type de document est désactivé (voir [Installation](installation.md#prérequis)).

### Une écriture bancaire existante n'est pas proposée

Les écritures bancaires ne sont proposées que si elles ont le même montant, ne sont pas encore liées à une transaction Qonto, et sont datées dans la [tolérance de date](configuration.md#correspondances-des-documents) (7 jours par défaut) de la transaction.

### Une transaction est liée à plusieurs écritures bancaires

L'erreur « Cette transaction Qonto est liée à plusieurs écritures bancaires » signifie que le lien Qonto de la transaction a été posé sur plus d'une écriture bancaire Dolibarr. Le champ **Qonto Transaction ID** des écritures bancaires indique la transaction à laquelle elles sont liées. Retrouvez les écritures qui portent cet identifiant (la recherche avancée de la transaction affiche l'erreur), et supprimez le doublon dans Dolibarr, avec son paiement, pour n'en garder qu'une. Le champ n'est pas modifiable depuis les écrans de Dolibarr : si aucune écriture ne doit être supprimée, demandez à votre administrateur de le vider dans la base de données.

### J'ai lié une transaction par erreur

[Déliez-la](reconciliation.md#délier-une-transaction). Le paiement et l'écriture bancaire sont conservés : supprimez-les dans Dolibarr s'ils étaient erronés, puis liez à nouveau la transaction.

### « Votre session a expiré »

Votre session Dolibarr s'est terminée pendant que la page était ouverte. Rechargez la page et reconnectez-vous.

## Relevés

### Les soldes diffèrent entre Dolibarr et Qonto

Ouvrez le premier mois qui présente un écart sur la [page de rapprochement](reconciliation.md) : une transaction n'est pas saisie dans Dolibarr, saisie deux fois, ou saisie avec un autre montant. Vérifiez aussi le solde initial du compte bancaire dans Dolibarr : s'il est faux, tous les mois sont décalés.

### Un relevé n'est pas importé

Qonto émet le relevé d'un mois après la fin de ce mois. Les relevés déjà présents dans Dolibarr sont ignorés : relancez simplement l'import plus tard.

## Factures électroniques fournisseurs

### Qonto n'est pas proposé comme plateforme dans EInvoicing

EInvoicing 1.4.0 ou supérieur est nécessaire, et QontoSync doit être activé.

### Aucune facture électronique n'est reçue

- Le mode sandbox de QontoSync doit être désactivé : Qonto ne propose pas la facturation électronique dans sa sandbox.
- La réception des factures électroniques doit être activée sur votre organisation Qonto.
- La réception des factures électroniques d'achat doit être activée dans EInvoicing.

Voir [Factures électroniques fournisseurs](einvoicing.md).
