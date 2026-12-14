EasyTransac pour OpenCart 3
==============================

Version du module : 1.0.48
Compatibilite cible : OpenCart 3
Format : extension OCMOD (.ocmod.zip)

1. PRESENTATION
---------------
Ce module integre EasyTransac dans le tunnel de commande OpenCart 3.

Fonctionnalites presentes dans le code :
- paiement par carte EasyTransac ;
- carte en redirection ou via Drop-in ;
- Apple Pay / Google Pay dans le contexte Drop-in lorsque l'environnement EasyTransac le permet ;
- prelevement SEPA ;
- Pay by Bank ;
- paiement One Click / carte enregistree pour les clients eligibles ;
- MultiplePayments ;
- Rebill ;
- prise en compte des abonnements natifs OpenCart compatibles ;
- remboursement total ou partiel depuis l'administration ;
- annulation des plans Rebill / MultiplePayments compatibles ;
- historique EasyTransac sur la commande ;
- configuration EasyTransac au niveau du produit ;
- notifications serveur avec verification de signature.

2. REBILL ET MULTIPLEPAYMENTS : AUCUN CRON OPENCART
---------------------------------------------------
Ce module ne contient pas et ne necessite pas de cron OpenCart pour executer les echeances Rebill ou MultiplePayments.

La planification et l'execution des echeances sont gerees cote EasyTransac. EasyTransac envoie ensuite des notifications serveur a OpenCart. La route notify() du module joue le role d'interpreteur : apres verification de la signature, elle synchronise les donnees EasyTransac locales, l'echeancier, l'historique et le statut de la commande et, lorsque le contexte le permet, la progression de l'abonnement natif OpenCart.

Le retour navigateur du client ne remplace pas ce mecanisme. Pour les mises a jour asynchrones Rebill/MultiplePayments, la notification serveur EasyTransac est le mecanisme de synchronisation a conserver.

Ne configurez donc pas de cron local pour declencher les paiements recurrents EasyTransac.

3. MODES PRODUIT
----------------
Standard
  Paiement ponctuel classique. Les moyens disponibles dependent de la configuration generale du module.

MultiplePayments
  Paiement echelonne configure sur la fiche produit. Le code prend en charge un espacement journalier ou mensuel. Les bornes actuellement appliquees sont 2 a 6 pour le mode journalier et 1 a 3 pour le mode mensuel.

Rebill
  Paiement recurrent EasyTransac. Le module peut egalement detecter un abonnement natif OpenCart et le mapper vers Rebill lorsque sa frequence est supportee.

Regles de panier recurrent/echelonne
  Le code impose des controles specifiques : un seul produit recurrent/echelonne par commande, achete seul et avec une quantite de 1. Pay by Bank et One Click ne sont pas proposes dans les contextes recurrents/echelonnes concernes.

Prix minimum
  Le code de configuration produit impose actuellement un prix minimum de 100 pour les modes MultiplePayments et Rebill. En dessous de ce seuil, le mode est ramene a standard.

4. INSTALLATION
---------------
1. Importer l'archive .ocmod.zip depuis Extensions > Installer.
2. Aller dans Extensions > Extensions > Payments.
3. Installer puis activer EasyTransac.
4. Configurer les moyens de paiement souhaites et leurs cles API.
5. Configurer les statuts OpenCart utilises pour les paiements en attente, acceptes, refuses/echoues, annules et rembourses.
6. Choisir le mode carte (redirect ou Drop-in) et les options associees.
7. Enregistrer la configuration.
8. Actualiser les modifications/cache OpenCart si necessaire.
9. Effectuer un paiement de test et verifier la reception de la notification EasyTransac ainsi que la mise a jour de la commande.

5. ROUTES PRINCIPALES
---------------------
Notification : index.php?route=extension/payment/easytransac/notify
Succes       : index.php?route=extension/payment/easytransac/success
Annulation   : index.php?route=extension/payment/easytransac/cancel
Echec        : index.php?route=extension/payment/easytransac/failed
Confirmation : index.php?route=extension/payment/easytransac/confirm
Validation   : index.php?route=extension/payment/easytransac/validate
One Click    : index.php?route=extension/payment/easytransac/oneClick
Drop-in      : index.php?route=extension/payment/easytransac/dropinSession

La route de notification doit etre accessible publiquement par EasyTransac. Elle ne doit pas etre bloquee par une authentification HTTP, une page de maintenance ou une regle de securite empechant les callbacks EasyTransac.

6. BASE DE DONNEES
------------------
Le module cree et maintient des tables dediees avec le prefixe OpenCart pour :
- les transactions EasyTransac ;
- les references client/carte utilisees notamment par One Click ;
- les echeanciers Rebill / MultiplePayments ;
- les messages et l'historique fonctionnel ;
- les remboursements ;
- la configuration EasyTransac des produits ;
- la sauvegarde des reglages du module.

Les creations/migrations sont gerees par le modele du module pendant l'installation et les mises a jour.

7. NOTIFICATIONS ET SECURITE
----------------------------
Le traitement de notification :
1. lit les donnees recues ;
2. determine le contexte et la cle API correspondante ;
3. verifie la signature EasyTransac via le SDK embarque ;
4. refuse les notifications invalides avant toute mise a jour metier ;
5. met a jour transaction/echeancier/messages ;
6. met a jour l'historique et le statut de la commande ;
7. synchronise l'abonnement natif lorsque cela s'applique.

Les cles API ne doivent jamais etre journalisees. Dans cette archive auditee, le diagnostic d'erreur de signature du SDK a ete corrige pour omettre explicitement la cle API.

Le mode debug doit etre active uniquement pour le diagnostic, car les payloads peuvent contenir des metadonnees de transaction ou de client.

8. REMBOURSEMENT ET ANNULATION
------------------------------
Le back-office permet, selon le type et l'etat de la transaction :
- le remboursement total ou partiel ;
- l'annulation d'un plan Rebill / MultiplePayments actif.

Les actions administratives sont soumises aux permissions OpenCart et les remboursements sont historises.

9. SDK
------
Le SDK PHP EasyTransac est embarque dans :
upload/system/library/easytransac/

Toute mise a jour du SDK doit etre suivie de tests de non-regression sur la signature des notifications, le paiement, One Click, le remboursement et l'annulation.

10. TESTS RECOMMANDES APRES INSTALLATION / MISE A JOUR
-----------------------------------------------------
- paiement carte accepte ;
- paiement refuse / echec ;
- abandon / annulation ;
- Drop-in si active ;
- SEPA si active ;
- Pay by Bank si active ;
- One Click si active ;
- reception d'une notification signee ;
- remboursement partiel et total ;
- annulation d'un plan compatible ;
- MultiplePayments avec notification intermediaire puis fin d'echeancier ;
- Rebill et synchronisation de l'abonnement natif lorsqu'il est utilise.

11. NOTES D'AUDIT DE CETTE LIVRAISON
------------------------------------
- 90 fichiers PHP controles syntaxiquement : aucune erreur de syntaxe PHP detectee.
- aucune implementation cron trouvee dans le module ; le fonctionnement Rebill/MultiplePayments repose sur les notifications EasyTransac.
- correction d'un diagnostic SDK qui pouvait journaliser la cle API lors d'une erreur de signature.
- textes FR/EN de la fiche produit realignes : Rebill et le mapping des abonnements natifs sont deja implementes dans cette version.
- correction d'un probleme d'encodage dans un message francais du catalogue.

Avant toute mise en production, effectuer une sauvegarde complete et valider les parcours sur un environnement de test avec les cles EasyTransac correspondant a l'environnement utilise.
