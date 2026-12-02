# Documentation de QontoSync

[English](../index.md)

QontoSync est un module Dolibarr de rapprochement bancaire manuel entre Qonto et Dolibarr. Il lit vos transactions Qonto en temps réel via l'API Qonto, sans stocker de données bancaires sur des serveurs tiers.

## Pour commencer

1. [Installation](installation.md) : prérequis, installation, mise à jour, identifiants API Qonto.
2. [Configuration](configuration.md) : connexion à l'API, modes de paiement, format de référence des relevés, affichage.
3. [Droits](permissions.md) : ce que permet chaque droit QontoSync. À lire avant de les attribuer.

## Utilisation

- [Rapprochement](reconciliation.md) : lier les transactions Qonto aux écritures bancaires, factures, taxes, salaires et notes de frais de Dolibarr, ou créer des paiements divers.
- [Relevés bancaires](statements.md) : comparer les soldes mensuels de Dolibarr et Qonto, importer les relevés PDF Qonto.
- [Factures électroniques fournisseurs](einvoicing.md) : recevoir les factures électroniques fournisseurs de Qonto via le module EInvoicing.
- [FAQ](faq.md) : questions fréquentes et messages d'erreur.

## Contribuer

- [Environnement de développement](development.md) : installation, contrôles du code, lab de test et fausse API Qonto.
- [Journal des modifications](../../ChangeLog.md) (en anglais)
