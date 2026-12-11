# Rapprochement

[Documentation](index.md) · [English](../reconciliation.md)

Menu **Banques/Caisses > QontoSync > Rapprochement**. Nécessite le droit *Rapprochement bancaire : consulter* ; les actions nécessitent les autres droits *Rapprochement bancaire* (voir [Droits](permissions.md)).

## Charger les transactions

1. Choisissez le **Mois / Année** et le **Compte bancaire**. Seuls les comptes bancaires Dolibarr ouverts liés à un compte Qonto sont proposés (voir [Configuration](configuration.md#relier-un-compte-bancaire-dolibarr-à-qonto)) ; si aucun n'est lié, un message demande de les lier dans la configuration.
2. Cliquez sur **Rechercher**.

Les transactions Qonto réglées dans le mois sont lues en direct sur Qonto et listées avec leur date, leur libellé, leur référence Qonto et leur montant. Rien n'est copié depuis Qonto tant que vous ne liez pas une transaction.

Après une action (liaison, déliaison, création d'un paiement divers ou d'un virement interne), la liste est mise à jour avec les transactions déjà chargées, sans relire Qonto. Cliquez sur **Rechercher** pour voir les dernières transactions de Qonto. Deux heures après la dernière lecture, l'action suivante relit Qonto. Si cette mise à jour échoue, la liste reste affichée mais ne peut pas être utilisée tant que vous n'avez pas cliqué à nouveau sur **Rechercher**.

Le commutateur en forme d'œil, à côté du bouton de recherche, masque les transactions déjà rapprochées. Il est mémorisé pour chaque utilisateur.

## Lire la liste

La colonne **Correspondance** indique l'état de chaque transaction :

- **Lié (# id)** : la transaction est déjà liée à une écriture bancaire Dolibarr. Le badge ouvre l'écriture.
- **Une liste déroulante** : la transaction n'est pas liée, et QontoSync a trouvé des éléments Dolibarr du même montant. Ils sont regroupés par type :
  - **Écritures bancaires** : écritures Dolibarr pas encore liées à Qonto, datées dans la [tolérance de date](configuration.md#correspondances-des-documents) de la transaction ;
  - **factures clients** et **factures fournisseurs**, **TVA**, **charges sociales**, **salaires** et **notes de frais** impayés, dans l'[historique maximum](configuration.md#correspondances-des-documents). Pour une facture en devise étrangère, le montant dans la devise de la facture est aussi comparé au montant de la transaction dans cette devise.
- **Aucune correspondance trouvée** : rien n'a exactement le même montant. Utilisez la [recherche avancée](#recherche-avancée) ou [créez un paiement divers](#créer-un-paiement-divers).
- **Erreur : Trop de correspondances trouvées en base** : plusieurs écritures bancaires Dolibarr sont liées à cette transaction. Corrigez les liens avant de continuer (voir la [FAQ](faq.md#une-transaction-est-liée-à-plusieurs-écritures-bancaires)).

## Lier des transactions

1. Dans la colonne **Correspondance**, choisissez l'élément correspondant de chaque transaction à lier. Un élément déjà choisi pour une transaction est désactivé dans les autres listes.
2. Cliquez sur **Valider** (en haut à droite) pour lier d'un coup toutes les transactions choisies.

Selon l'élément choisi :

- **Écriture bancaire existante** : l'écriture est liée à la transaction Qonto, ses dates sont mises à jour avec celles de Qonto, et elle est rapprochée avec la [référence de relevé](configuration.md#format-des-relevés-bancaires).
- **Document** (facture, TVA, charge sociale, salaire, note de frais) : le paiement du document est créé avec son écriture bancaire, avec le [mode de paiement](configuration.md#correspondances-types-de-paiements) du type de transaction. L'écriture bancaire est libellée comme un paiement saisi dans Dolibarr, avec la seule catégorie du paiement (par exemple `(CustomerInvoicePayment)`, affiché *Paiement de facture client*), et ses liens mènent au paiement et au tiers ; elle est liée et rapprochée, et le document est classé payé s'il ne reste rien à payer.

Un message indique le nombre de transactions liées et d'échecs. Un élément qui ne correspond plus à sa transaction, parce qu'il a été payé ou que son montant a changé dans Dolibarr depuis l'affichage de la page, n'est pas lié et compte comme un échec : la page est actualisée avec les correspondances trouvées à ce moment-là.

## Recherche avancée

Pour un paiement partiel, un paiement qui couvre plusieurs factures, ou un document dont le montant ne correspond pas, ouvrez le menu d'actions (☰) de la transaction, puis **Recherche avancée**. La fenêtre affiche :

- les **détails de la transaction Qonto** : libellé, date, montant, type et référence ;
- si la transaction est déjà liée, les documents payés par son écriture bancaire ;
- sinon, les **documents en attente**, avec un champ de recherche (référence, tiers...).

Cliquez sur la référence d'un document pour ouvrir sa fiche Dolibarr dans un nouvel onglet.

Cochez les documents à payer. Le **Montant à imputer** de chaque document coché est rempli automatiquement avec le reste à payer du document (négatif pour un avoir), et vidé quand vous le décochez. Saisir un montant dans le champ d'un document le coche, vider le champ le décoche. Vous pouvez modifier les montants, puis cliquer sur **Valider**. Saisissez-les avec une virgule ou un point pour les centimes, avec ou sans séparateur des milliers : `1234,56`, `1 234,56`, `1.234,56` et `1,234.56` sont tous lus 1 234,56. Un séparateur unique suivi de trois chiffres sépare les milliers : `1.234` vaut 1 234.

Le bas de la fenêtre reste visible pendant le défilement : il affiche en temps réel le **montant de la transaction**, le **total imputé** sur les documents cochés et le **reste à imputer**, à côté du bouton **Valider**. Ces trois montants ont le signe de la transaction, comme en haut de la fenêtre : pour un débit de 100 €, une facture fournisseur de 100,00 compte -100,00 dans le total imputé. Le reste à imputer est orange tant qu'il reste un montant à répartir, vert à 0,00, et devient un **dépassement** en rouge quand le total imputé dépasse la transaction. **Valider** reste grisé tant que le reste à imputer n'est pas à 0,00. Pour un **remboursement** (avoirs clients remboursés par un débit, avoirs fournisseurs ou crédit de TVA remboursés par un crédit), les montants à imputer saisis sur les avoirs sont négatifs : un débit de 100 € se répartit en -100,00 sur les avoirs clients. Le signe de chaque montant est libre, comme sur les factures : un montant positif sur un avoir solde un trop-remboursé (un fournisseur vous a trop remboursé et vous lui renvoyez la différence), comme un montant négatif sur une facture corrige un trop-payé.

Règles :

- Une transaction ne peut payer plusieurs **factures** que si elles sont du même type et du **même tiers**. Les avoirs de ce tiers peuvent être inclus.
- **TVA, charges sociales, salaires et notes de frais** se paient un par un.
- Le total imputé doit être égal au montant de la transaction (reste à imputer à 0,00). Un document peut, lui, n'être payé qu'en partie : il reste impayé pour le reste de son montant.

**Factures en devises étrangères** (module Multi-devises) : quand la transaction Qonto a été faite dans la devise des factures, le paiement est quand même enregistré en euros, au montant de la ligne bancaire, et chaque facture reçoit sa part du montant dans cette devise : son montant imputé en euros / le montant de la transaction en euros × le montant de la transaction dans cette devise. Une facture entièrement payée dans sa devise est clôturée automatiquement : classée payée s'il ne reste rien non plus en euros, sinon clôturée avec un écart de change (code de clôture `ExchangeRate`, affichée « Payée (partiellement) »). Une facture pas entièrement payée dans sa devise reste impayée. Des factures dans la devise de la transaction et des factures dans une autre devise ne peuvent pas être payées par la même transaction.

## Créer un paiement divers

Pour une transaction sans document dans Dolibarr (frais bancaires, remboursement...), ouvrez le menu d'actions (☰) de la transaction, puis **Paiement divers**. Vérifiez la date, le libellé et le montant, choisissez le **Compte comptable**, et joignez un fichier si besoin (le justificatif, par exemple). À la confirmation, le paiement divers est créé avec son écriture bancaire, lié à la transaction et rapproché. Le fichier est enregistré dans les documents du paiement divers. Si le fichier ne peut plus être lu au moment de la confirmation (déplacé, supprimé, ou sur un lecteur qui n'est plus connecté), un message le signale et la fenêtre reste ouverte : choisissez le fichier à nouveau.

Cette action nécessite le droit *Rapprochement bancaire : créer des paiements divers*.

## Créer un virement interne

Pour une transaction qui déplace de l'argent entre deux de vos comptes bancaires (vers un compte épargne, vers la caisse, depuis une autre banque...), ouvrez le menu d'actions (☰) de la transaction, puis **Virement interne**. Vérifiez la date, le libellé et le montant, puis choisissez :

- l'autre compte bancaire : **Vers** pour un débit (l'argent quitte le compte de la transaction), **De** pour un crédit (l'argent arrive sur ce compte). Les comptes clos ne sont pas proposés ;
- le **Type** de paiement (virement par défaut ; un virement avec un compte de caisse est toujours enregistré en espèces, comme dans Dolibarr) ;
- le **Libellé** des deux écritures bancaires, pré-rempli avec celui de la transaction ;
- le **Montant sur l'autre compte**, demandé seulement quand l'autre compte est dans une autre devise.

À la confirmation, le virement est créé comme le virement interne de Dolibarr (**Banques/Caisses > Virement interne**) : une écriture bancaire dans chaque compte, reliées entre elles. L'écriture du compte de la transaction est liée à la transaction et rapprochée. **L'écriture de l'autre compte n'est pas rapprochée** : rapprochez-la depuis son propre compte (depuis la page de rapprochement s'il s'agit d'un compte Qonto).

Cette action nécessite le droit *Rapprochement bancaire : créer des virements internes*.

## Délier une transaction

Ouvrez le menu d'actions (☰) d'une transaction liée, puis **Délier la transaction**. Le lien Qonto et le rapprochement (référence de relevé) de l'écriture bancaire sont retirés. **Le paiement et l'écriture bancaire sont conservés** : supprimez-les dans Dolibarr s'ils étaient erronés.
