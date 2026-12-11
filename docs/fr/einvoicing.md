# Factures électroniques fournisseurs (fournisseur EInvoicing)

[Documentation](index.md) · [English](../einvoicing.md)

QontoSync déclare **Qonto** comme plateforme agréée (PDP) du module communautaire [EInvoicing](https://github.com/Dolibarr/einvoicing), version 1.4.0 ou supérieure.

## Ce que fait le fournisseur

- **Réception uniquement** : les factures électroniques fournisseurs reçues par la plateforme agréée Qonto sont importées comme factures fournisseurs Dolibarr (PDF Factur-X, XML CII ou UBL). L'envoi de factures clients via Qonto n'est pas pris en charge par ce fournisseur.
- **Statuts renvoyés à Qonto** : un refus (avec un code motif AFNOR) rejette la facture sur Qonto, et « paiement transmis » / « encaissée » la marquent comme payée. « Approuvée » n'a pas d'équivalent dans l'API Qonto : le statut est seulement enregistré dans Dolibarr (avec une note), pour que l'approbation ou la validation d'une facture reçue fonctionne normalement. Les autres statuts du cycle de vie ne sont pas pris en charge.
- **Factures refusées sur Qonto** : une facture déjà refusée dans l'application Qonto au moment de son import est enregistrée comme refusée et classée abandonnée dans Dolibarr (comme un refus fait depuis Dolibarr) : elle n'entre jamais en comptabilité. La note du refus est conservée ; Qonto ne fournit pas de code motif AFNOR.

## Configuration

1. Renseignez les identifiants Qonto dans la [configuration de QontoSync](configuration.md#connexion-à-lapi), avec le **mode sandbox désactivé**.
2. Activez la réception des factures électroniques sur votre organisation Qonto, dans l'application Qonto.
3. Activez EInvoicing, ouvrez sa page de configuration (**Configuration > Modules > Facturation électronique**) et sélectionnez **Qonto** comme plateforme partenaire.

Aucun identifiant n'est à saisir dans EInvoicing : le slug, la clé API et le mode sandbox Qonto restent dans la configuration de QontoSync. Les options d'import (création automatique des fournisseurs et produits, lignes libres, produit générique...) sont les réglages `EINVOICING_*` d'EInvoicing.

## Synchronisation

Utilisez le bouton de synchronisation de la liste des documents d'EInvoicing, ou sa tâche planifiée (cron). Une facture dont le document ne peut pas être lu ou téléchargé n'est pas importée, et la synchronisation s'arrête sur elle : le compte rendu nomme la facture et l'action à faire, et les factures qui la suivent ne sont pas importées. Chaque synchronisation s'arrête de nouveau sur elle tant que son document ne peut pas être lu. Les autres plateformes partenaires d'EInvoicing se comportent de la même façon.

EInvoicing a une option cachée, `EINVOICING_ENABLE_POSTPONE_FLOWS`, qui saute une telle facture et importe les suivantes. Elle est désactivée par défaut parce que la facture sautée peut être perdue : une fois importée une facture mise à jour plus de `EINVOICING_SYNC_MARGIN_TIME_HOURS` (12 heures par défaut) après elle, elle n'est plus retentée, sauf si vous lancez une synchronisation à la main depuis une date antérieure.

## Sandbox

Qonto ne propose pas la facturation électronique dans sa sandbox. Avec le mode sandbox activé, rien ne peut être reçu. Qonto n'a qu'un seul environnement (choisi par le mode sandbox de QontoSync) : le commutateur « mode réel » d'EInvoicing n'a aucun effet sur ce fournisseur.
