# Droits

[Documentation](index.md) · [English](../permissions.md)

QontoSync est un outil comptable : ses droits sont destinés aux personnes chargées du rapprochement bancaire. **Ils ne vérifient pas les droits Dolibarr des documents qu'ils lisent ou paient** : un droit QontoSync accorde à lui seul les droits étendus ci-dessous, quels que soient les autres droits de l'utilisateur. Ne les attribuez qu'aux utilisateurs qui doivent disposer de ces droits étendus.

| Droit QontoSync | Ce qu'il permet | Droits étendus accordés (équivalent Dolibarr) |
|---|---|---|
| Rapprochement bancaire : consulter | [Page de rapprochement](reconciliation.md) : transactions Qonto du compte, écritures bancaires Dolibarr, et documents impayés de tous types avec leur tiers et leur reste à payer : factures clients et fournisseurs, TVA, charges sociales, **salaires (avec le nom du salarié et la période)**, notes de frais | Banque : consulter · Factures clients : consulter · Factures fournisseurs : consulter · Taxes : consulter · Salaires : tout consulter · Notes de frais : tout consulter |
| Rapprochement bancaire : lier | Crée les paiements des documents ci-dessus et leurs écritures bancaires, classe les documents payés (y compris la clôture d'un écart de change), lie une écriture bancaire existante (ses dates sont mises à jour) et rapproche les écritures avec la référence de relevé | Factures clients : émettre des paiements · Factures fournisseurs : créer · Taxes : créer · Salaires : créer/modifier · Notes de frais : payer · Banque : modifier et rapprocher |
| Rapprochement bancaire : délier | Retire le lien Qonto et le rapprochement (référence de relevé) d'une écriture bancaire du compte. Le paiement est conservé | Banque : rapprocher |
| Rapprochement bancaire : créer des paiements divers | Crée un paiement divers avec son écriture bancaire et son code comptable, le rapproche et enregistre la pièce jointe dans ses documents | Banque : modifier |
| Rapprochement bancaire : créer des virements internes | Crée un virement interne entre le compte de la transaction et un autre compte bancaire (une écriture bancaire dans chaque compte), rapproche l'écriture du compte de la transaction | Banque : saisir virements entre comptes · Banque : rapprocher |
| Relevés bancaires : consulter | [Page des relevés](statements.md) : soldes mensuels Dolibarr et Qonto, liste des relevés Qonto | Banque : consulter |
| Relevés bancaires : importer | Télécharge les relevés PDF Qonto dans les documents des relevés du compte bancaire | Banque : modifier (documents des relevés) |

Les actions s'utilisent depuis les pages : en pratique, le droit de consultation d'une page est nécessaire pour utiliser ses actions.

Les [factures électroniques fournisseurs](einvoicing.md) sont importées par le module EInvoicing : ce sont ses propres droits qui s'appliquent, pas ceux de QontoSync.
