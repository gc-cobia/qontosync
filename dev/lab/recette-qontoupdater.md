# Recette de `QontoUpdater` dans le lab

Procédure manuelle couvrant `update()`, `createVariousPayment()` et `unlinkTransaction()` de
`class/reconciliation/qontoupdater.class.php`, à travers l'écran **Rapprochement** (`reconciliation.php` →
`ajax/router.php` → `ajax/reconciliation.ctrl.php`). Toutes les transactions viennent de l'API Qonto
factice (`dev/qonto-mock/data/transactions.json`), compte principal `QONTO-MAIN`.

Les scénarios se jouent dans l'ordre : certains réutilisent l'état laissé par un autre (B1 avant A2,
B6 avant A12, B7 avant A13, B8 après A1, C après A).

## 0. Préparation

1. `dev/lab/up.sh --reset` (base vierge, API Qonto factice), connexion `admin` / `admin` sur
   `http://127.0.0.1:8091`.
2. Activer les modules **Taxes et charges sociales**, **Salaires**, **Notes de frais**. Factures et
   Fournisseurs le sont déjà (dépendances d'EInvoicing). **Comptabilité** reste désactivé (sauf B10).
3. Configuration QontoSync : modes de paiement VIR / CB / PRE / CHQ (posés par le lab).
4. Créer les clients **SARL DUPONT BATIMENT**, **CABINET LEROY AVOCATS**, **SAS NOVA CONSEIL**,
   **MUELLER GMBH** et un utilisateur salarié. Le fournisseur **AUDIT & CO EXPERTISE** est créé par le lab.
5. Créer les documents listés dans la colonne « Document » des tableaux, validés (factures, avoirs),
   approuvée pour la note de frais.
6. Écran : Banque → **Rapprochement Qonto**, compte `QONTO-MAIN`, mois de la transaction visée.

## 1. Vérifications communes

Après un rapprochement **réussi** :

| Point | Attendu |
|---|---|
| Message | « Transaction liée avec succès », la ligne passe à « Lié » |
| Ligne bancaire (compte `QONTO-MAIN`) | une seule, date de valeur = `settled_at`, date d'opération = `emitted_at` |
| Relevé | `num_releve` = `AAAA-MM` du `settled_at` (format par défaut `{Y}-{m}`), ligne rapprochée |
| Extrafield | `llx_bank_extrafields.qonto_id` = ID de la transaction |
| Paiement | mode VIR / CB / PRE selon le type d'opération Qonto, numéro = `reference` Qonto (mandat pour un prélèvement reçu) |
| Document | classé payé (sauf paiement partiel) |
| Logs | `dev/lab/var/log/php-error.log` vide ou absent |

Pour lire le motif d'un refus, activer le module **Journaux** (sortie fichier, niveau debug) : les messages de
`QontoUpdater` arrivent dans `dev/lab/var/documents/dolibarr.log`.

Après un **échec** : aucune nouvelle ligne bancaire, aucun paiement, aucun `qonto_id`, document toujours
impayé.

```sql
-- dev/tools/mariadb/bin/mariadb --no-defaults -h127.0.0.1 -P33306 -udolibarr -p"$(cat dev/lab/var/db-password)" dolibarr
SELECT b.rowid, b.amount, b.datev, b.dateo, b.num_releve, b.rappro, b.label, e.qonto_id
FROM llx_bank b LEFT JOIN llx_bank_extrafields e ON e.fk_object = b.rowid
WHERE e.qonto_id = '<id transaction>';
```

## 2. Scénarios

### A. Rapprochements réussis

| # | Type | Transaction | Document | Action | Attendu en plus du §1 |
|---|---|---|---|---|---|
| A1 | bank | `01a1bc57-585b-7b7f-8d42-4b8b350c16a1` AXA FRANCE IARD, −64,00, réglée le 10/11/2026 | écriture bancaire manuelle −64,00 au 10/11/2026 | suggestion « Écritures bancaires » | **aucune** nouvelle ligne : l'écriture existante prend les dates Qonto et le lien |
| A2 | cinv | `01a2085d-f49f-7a02-a662-02ae37e722c1` SARL DUPONT BATIMENT, +1 049,29 | facture client 1 049,29 | suggestion « Factures clients » | libellé `(CustomerInvoicePayment)`, tiers de la ligne = DUPONT, facture payée |
| A3 | cinv, plusieurs | `01a19c54-96d5-7833-a447-853e8f4127b9` DUPONT, +2 457,10 | 2 factures DUPONT : 2 000,00 + 457,10 | Recherche avancée, les 2 cochées | **un** paiement, **une** ligne, les 2 factures payées |
| A4 | cinv + avoir | `01a1bf1e-dc23-7cc0-a3fc-4e132ca006fb` CABINET LEROY, +1 382,62 | facture 1 500,00 + avoir −117,38 | Recherche avancée | un paiement, facture et avoir soldés |
| A5 | cinv partiel | `01a1df28-c671-7c65-8aac-a6cf78e6f281` LEROY (prélèvement reçu), +453,90 | facture 1 000,00 | Recherche avancée, 453,90 imputé | facture partiellement payée, non classée payée ; numéro du paiement = référence du mandat |
| A6 | cinv remboursement | `01a22129-0975-73ee-8c90-e6aa33ab97e4` débit −2 666,78 | avoir client DUPONT −2 666,78 | Recherche avancée | libellé `(CustomerInvoicePaymentBack)` |
| A6b | sinv remboursement | `01a15e34-7f6a-7adc-a65b-d9f0048c8fbd` crédit +5 469,60 | avoir fournisseur AUDIT & CO −5 469,60 | Recherche avancée | libellé `(SupplierInvoicePayment)` (pas de libellé de remboursement fournisseur dans Dolibarr), avoir soldé |
| A7 | sinv | `01a1d549-6fe4-7e1a-9716-280c40d5a622` AUDIT & CO, −904,27 | facture fournisseur 904,27 | suggestion « Factures fournisseurs » | libellé `(SupplierInvoicePayment)`, facture payée |
| A9 | vat | `01a0bec8-061e-7450-93d0-679644a4cb96` DGFIP TVA, −2 572,99 | déclaration de TVA 2 572,99 | suggestion « TVA » | libellé `(VATPayment)`, TVA payée |
| A10 | vat crédit | `01a181b1-6dd9-7af2-97f0-5b9b5ea16231` crédit +9 116,34 | TVA −9 116,34 (si Dolibarr accepte de la saisir) | Recherche avancée | paiement **négatif**, TVA soldée |
| A11 | social | `01a1acdc-6467-74a9-bf3a-ad727d957179` URSSAF, −3 940,18 | charge sociale 3 940,18 | suggestion | libellé `(SocialContributionPayment)`, charge payée |
| A12 | salary | `01a2226d-6614-78af-8846-f43b45664cf5` Salaire Karim HADDAD, −2 443,02 | salaire 2 443,02 | suggestion | libellé `(SalaryPayment)`, salaire payé |
| A13 | expense | `01a1d079-cf72-7a4c-ad88-eb4293af47c4` EDF, −180,79 | note de frais **approuvée** 180,79 | suggestion | libellé `(ExpenseReportPayment)`, note **classée payée** |
| A14 | divers | `01a1e4d6-0af0-7aef-bc57-da3d26df4117` GITHUB (carte), −15,24 | — | « Paiement divers », sans Comptabilité | paiement divers au débit, montant 15,24, lié |

### B. Refus : rien ne doit être écrit

| # | Cas | Mise en place | Attendu |
|---|---|---|---|
| B1 | Document payé entre l'affichage et le clic | afficher A2, classer la facture payée dans un autre onglet, puis valider A2 | « Échec lors de la liaison », §1 échec ; rouvrir la facture avant de jouer A2 |
| B2 | Tiers différents | `01a15e06-511f-76b5-81ed-6c2627dd0de0` NOVA, +7 495,54 : factures DUPONT 5 000,00 + LEROY 2 495,54 | échec, aucune des deux payée |
| B3 | Types mélangés | même transaction : facture + TVA cochées | « Vous ne pouvez pas mélanger… » (refus du contrôleur) |
| B4 | Total ≠ transaction | même transaction : facture NOVA 7 495,53 | « Le montant total imputé dépasse… » |
| B5 | Transaction déjà liée | après A2 : la relier à une 2ᵉ facture DUPONT de 1 049,29 | échec, une seule ligne pour la transaction |
| B6 | Module désactivé après l'affichage | afficher A12, désactiver Salaires, valider, puis réactiver | échec, rien de créé |
| B7 | Note de frais validée, pas approuvée | A13 avant approbation (forcée si absente des suggestions) | absente des suggestions ou échec |
| B8 | Écriture déjà liée | après A1 : `01a11bc4-0bfe-7f44-8a27-c85334f20050` AXA d'octobre, −64,00, vers l'écriture de A1 | échec, dates de l'écriture inchangées |
| B9 | Rollback après création du paiement | `01a14fed-4034-7364-a3fa-a9dc2ed8202d` MUELLER, +8 067,62, facture 8 067,62 ; constante `BANK_STATEMENT_REGEX_RULE` = `^XX` | échec, **ni paiement, ni ligne, ni `qonto_id`**, facture impayée ; sans la constante, le même rapprochement réussit |
| B10 | Paiement divers, Comptabilité active, sans compte comptable | `01a2212f-1c00-7c51-b721-7310cd058230` Salaire Jean MARTIN | « Échec de la création du paiement divers » ; désactiver Comptabilité ensuite |

### C. Délier

| # | Cas | Attendu |
|---|---|---|
| C1 | Délier A2 | « Transaction déliée avec succès » ; ligne et paiement conservés, `qonto_id` NULL, `rappro` 0, `num_releve` NULL |
| C2 | Relier la transaction de C1 par « Écritures bancaires » | même ligne réutilisée, pas de 2ᵉ paiement |
| C3 | Délier puis relier A1 | idem, l'écriture n'est jamais dupliquée |

## 3. Hors de portée du lab

Les contrôles internes de `update()` ne sont pas atteignables depuis l'écran : type vide ou inconnu,
transaction sans ID ou non réglée, ID ≤ 0, ligne d'un autre compte, autre entité. Le contrôleur les filtre
avant, les transactions non réglées ne sont pas listées (filtre sur `settled_at`), et Multicompany n'est
pas dans le lab. Le multidevise n'est pas couvert pour l'instant.
