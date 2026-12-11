# Relevés bancaires

[Documentation](index.md) · [English](../statements.md)

Menu **Banques/Caisses > QontoSync > Relevés**. Nécessite le droit *Relevés bancaires : consulter* ; l'import nécessite *Relevés bancaires : importer* (voir [Droits](permissions.md)).

## Comparer les soldes

Choisissez l'**Année** et le **Compte bancaire**, puis cliquez sur **Rechercher**. Seuls les comptes bancaires Dolibarr ouverts liés à un compte Qonto sont proposés (voir [Configuration](configuration.md#relier-un-compte-bancaire-dolibarr-à-qonto)) ; si aucun n'est lié, un message demande de les lier dans la configuration. Pour chaque mois, le tableau affiche :

| Colonne | Contenu |
|---|---|
| **Mois** | |
| **Dolibarr / Qonto – Solde initial** | Le solde en début de mois dans Dolibarr et sur Qonto, et l'**Écart** entre les deux |
| **Dolibarr / Qonto – Solde final** | Le solde en fin de mois, et l'**Écart** |
| **Relevés** | Si le relevé PDF Qonto du mois existe, et s'il est déjà dans Dolibarr |

Un écart différent de zéro signifie que Dolibarr et Qonto ne concordent pas pour ce mois : une transaction manque, est en double ou a un mauvais montant dans Dolibarr. Ouvrez ce mois sur la [page de rapprochement](reconciliation.md) pour la retrouver.

## Importer les relevés Qonto

Cliquez sur **Importer** pour télécharger dans Dolibarr les relevés PDF Qonto de l'année choisie. Chaque relevé est enregistré dans les documents du relevé du compte bancaire dont la référence suit le [format des relevés](configuration.md#format-des-relevés-bancaires), par exemple `2026-03/2026-03.pdf` : c'est le relevé des écritures bancaires rapprochées par QontoSync ce mois-là, que vous retrouvez depuis **Banques/Caisses > le compte > Relevés**.

Les relevés déjà présents dans Dolibarr sont ignorés : l'import peut donc être relancé à tout moment, par exemple chaque mois une fois que Qonto a émis le nouveau relevé. Un message indique le nombre de relevés téléchargés et d'échecs.
