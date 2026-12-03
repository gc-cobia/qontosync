# Installation

[Documentation](index.md) · [English](../installation.md)

## Prérequis

- Dolibarr 24 ou 25, PHP 8.2 ou supérieur.
- Le module natif **Banques et Caisses** (`modBanque`) doit être activé.

Les modules suivants sont optionnels. QontoSync vérifie qu'ils sont activés avant de proposer leurs documents au rapprochement :

| Module | Utilisé pour |
|---|---|
| **Factures clients** (`modFacture`) | Factures clients |
| **Factures fournisseurs** (`modFournisseur`) | Factures fournisseurs |
| **Taxes, charges sociales et dividendes** (`modTax`) | TVA et charges sociales |
| **Salaires** (`modSalaries`) | Salaires |
| **Notes de frais** (`modExpenseReport`) | Notes de frais |
| **Multi-devises** | Factures en devises étrangères |
| Module communautaire **EInvoicing**, 1.4.0 ou supérieur | [Factures électroniques fournisseurs](einvoicing.md) reçues par Qonto. Avec une version plus ancienne, Qonto n'est pas proposé comme plateforme. |

## Installer le module

1. Téléchargez l'archive `module_qontosync-x.y.zip` de la dernière version.
2. Déployez-la depuis l'onglet **Déployer/Installer un module externe** de **Accueil > Configuration > Modules/Applications**, ou décompressez-la dans le répertoire `custom` de Dolibarr (vous obtenez `custom/qontosync/`).
3. Activez **QontoSync** dans **Accueil > Configuration > Modules/Applications**.
4. [Configurez le module](configuration.md).
5. [Attribuez les droits](permissions.md) aux personnes chargées du rapprochement bancaire.

Le module ajoute le menu **Banques/Caisses > QontoSync**, avec les pages **Rapprochement** et **Relevés**.

## Mise à jour

Pour savoir si une version plus récente est publiée, utilisez le bouton **Vérifier les mises à jour des modules externes** de **Accueil > Configuration > Modules/Applications**. Votre serveur Dolibarr lit alors le numéro de la dernière version sur GitHub. Dolibarr se contente de signaler la nouvelle version : téléchargez-la et installez-la vous-même.

Remplacez les fichiers de `custom/qontosync/` par ceux de la nouvelle version. Il peut ensuite être nécessaire de désactiver puis réactiver QontoSync dans **Accueil > Configuration > Modules/Applications** pour que les nouveautés de la version soient prises en compte. Les réglages sont conservés.

## Identifiants API Qonto

QontoSync se connecte à Qonto avec l'**identifiant** (slug) et la **clé secrète** de votre organisation Qonto :

1. Connectez-vous à l'[application web Qonto](https://app.qonto.com).
2. Si vous avez plusieurs organisations, choisissez celle à connecter.
3. Ouvrez **Intégrations et partenariats > Clé API**. L'identifiant y est affiché ; cliquez sur **Générer** si vous n'avez pas encore de clé secrète.

La clé secrète donne accès en lecture à vos données bancaires : gardez-la confidentielle. Pour essayer le module sans toucher à vos vrais comptes, inscrivez-vous sur le [portail développeur Qonto](https://developers.qonto.com/) pour obtenir une organisation sandbox, et utilisez le [mode sandbox](configuration.md#connexion-à-lapi).

Liens utiles :
- [Portail développeur Qonto](https://developers.qonto.com/) : accès à la sandbox.
- [Documentation de l'API Qonto](https://docs.qonto.com/) : points de terminaison et détails sur la sandbox.
- Centre d'aide Qonto : questions sur les permissions de votre compte professionnel.
