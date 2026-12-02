# QontoSync pour Dolibarr

[English](README.md)

Module de rapprochement bancaire manuel entre Qonto et Dolibarr, fonctionnant en temps réel sans stockage de données bancaires sur des serveurs tiers.

## Fonctionnalités

- **Transactions en temps réel** : les transactions Qonto d'un mois sont lues en direct via l'API Qonto, avec un mode sandbox pour essayer sans risque.
- **Rapprochement** : suggestions d'écritures bancaires, factures clients/fournisseurs, TVA, charges sociales, salaires et notes de frais correspondants ; paiements partiels et multi-factures ; validation par lot ; paiements divers ; déliaison en un clic.
- **Relevés bancaires** : soldes mensuels comparés entre Dolibarr et Qonto, relevés PDF Qonto importés dans Dolibarr.
- **Multi-devise** : factures en devises étrangères, avec clôture automatique de l'écart de change.
- **Factures électroniques fournisseurs** : Qonto comme plateforme agréée (PDP) du module [EInvoicing](https://github.com/Dolibarr/einvoicing).

## Démarrage rapide

Nécessite Dolibarr 24–25, PHP 8.2+ et le module **Banques et Caisses**.

1. Copiez le dossier `qontosync` dans votre répertoire `custom` de Dolibarr.
2. Activez le module dans **Accueil > Configuration > Modules/Applications**.
3. Renseignez votre identifiant et votre clé API Qonto dans la configuration du module.
4. Accédez au menu **Banques/Caisses > QontoSync** pour commencer le rapprochement.

> **Avant d'attribuer les droits QontoSync**, lisez [Droits](docs/fr/permissions.md) : ils accordent des droits étendus sur les factures, taxes, salaires et notes de frais.

## Documentation

La documentation complète est dans [`docs/fr/`](docs/fr/index.md) :

- [Installation](docs/fr/installation.md) · [Configuration](docs/fr/configuration.md) · [Droits](docs/fr/permissions.md)
- [Rapprochement](docs/fr/reconciliation.md) · [Relevés bancaires](docs/fr/statements.md) · [Factures électroniques fournisseurs](docs/fr/einvoicing.md) · [FAQ](docs/fr/faq.md)
- [Environnement de développement](docs/fr/development.md) · [Journal des modifications](ChangeLog.md) (en anglais)

---
Développé pour Dolibarr.
