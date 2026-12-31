<?php
/**
 * Non-régression de la CHAÎNE DE VENTE : devis → commande → facture → paiement.
 *
 * Vérifie les invariants qui, s'ils cassent, se voient en caisse ou chez le client — et non
 * dans les logs. L'incident du 2026-10-21 (TVA à 20 % au lieu de 5,5 % sur 7 lignes, 2 factures
 * parties chez des clients) serait tombé ici, sur le tout premier contrôle.
 *
 * Tout se fait dans une transaction ANNULÉE : aucune donnée ne subsiste. Mails et synchro
 * PrestaShop coupés en mémoire par précaution.
 *
 * Usage  : php7.4 test/mmi/chaine_vente_test.php [--verbose]
 * Sortie : 0 si tout passe, 1 sinon.
 *
 * NE PAS LANCER EN PRODUCTION.
 */

chdir(__DIR__.'/../../htdocs');
require_once __DIR__.'/../../htdocs/master.inc.php';
require_once DOL_DOCUMENT_ROOT.'/societe/class/societe.class.php';
require_once DOL_DOCUMENT_ROOT.'/product/class/product.class.php';
require_once DOL_DOCUMENT_ROOT.'/comm/propal/class/propal.class.php';
require_once DOL_DOCUMENT_ROOT.'/commande/class/commande.class.php';
require_once DOL_DOCUMENT_ROOT.'/compta/facture/class/facture.class.php';
require_once DOL_DOCUMENT_ROOT.'/compta/paiement/class/paiement.class.php';
require_once DOL_DOCUMENT_ROOT.'/core/class/discount.class.php';
require_once DOL_DOCUMENT_ROOT.'/core/class/html.form.class.php';
require_once DOL_DOCUMENT_ROOT.'/user/class/user.class.php';

global $db, $conf, $user, $langs, $mysoc;

// --- Garde-fous : rien ne doit sortir de la machine
$conf->global->MAIN_DISABLE_ALL_MAILS = 1;
$conf->global->MMIPRESTASYNC_SYNC = 0;
$langs->setDefaultLang('fr_FR');

if (empty($user) || empty($user->id)) {
    $user = new User($db);
    $r = $db->query('SELECT rowid FROM '.MAIN_DB_PREFIX.'user WHERE admin = 1 AND statut = 1 ORDER BY rowid LIMIT 1');
    $user->fetch($db->fetch_object($r)->rowid);
    $user->getrights();
}

$VERBOSE = in_array('--verbose', $argv, true);
$fails = 0; $oks = 0;
function check($label, $got, $want)
{
    global $fails, $oks, $VERBOSE;
    $ok = ($got === $want);
    if ($ok) { $oks++; } else { $fails++; }
    if (!$ok || $VERBOSE) {
        printf("%s %-62s got=%s want=%s\n", $ok ? '  ok  ' : 'FAIL  ', $label,
            var_export($got, true), var_export($want, true));
    }
}
function etape($t) { printf("\n== %s ==\n", $t); }

/** Les taux de TVA que le formulaire propose réellement : une valeur hors liste casse la saisie. */
function tauxProposes($db)
{
    global $mysoc;
    $form = new Form($db);
    $ach = new Societe($db);
    $r = $db->query("SELECT rowid FROM ".MAIN_DB_PREFIX."societe WHERE client > 0 AND fk_pays = ".((int) $mysoc->country_id)." LIMIT 1");
    $o = $r ? $db->fetch_object($r) : null;
    if ($o) { $ach->fetch((int) $o->rowid); }
    preg_match_all('/<option[^>]*value="([^"]*)"/', $form->load_tva('tva_tx', -1, $mysoc, $ach, 0, 0, '', false, 1), $m);
    return $m[1];
}

/** Invariants d'un document de vente, quel qu'il soit. */
function controleDocument($db, $obj, $nom, $taux)
{
    $sHT = 0.0; $sTVA = 0.0; $sTTC = 0.0;
    foreach ($obj->lines as $l) {
        $sHT += (float) $l->total_ht; $sTVA += (float) $l->total_tva; $sTTC += (float) $l->total_ttc;
        // 1. cohérence arithmétique de la ligne
        check($nom.' : ligne '.$l->ref.' HT+TVA = TTC',
            abs(((float) $l->total_ht + (float) $l->total_tva) - (float) $l->total_ttc) < 0.011, true);
        // 2. la TVA de la ligne suit son propre taux
        check($nom.' : ligne '.$l->ref.' TVA conforme au taux '.$l->tva_tx,
            abs(((float) $l->total_ht * (float) $l->tva_tx / 100) - (float) $l->total_tva) < 0.02, true);
        // 3. le taux existe dans la liste proposée par le formulaire — le défaut du 2026-10-21
        check($nom.' : ligne '.$l->ref.' taux '.$l->tva_tx.' propose par le formulaire',
            in_array((string) price2num($l->tva_tx), $taux, true), true);
        // 4. le taux est celui du produit
        if (!empty($l->fk_product)) {
            $p = new Product($db); $p->fetch((int) $l->fk_product);
            check($nom.' : ligne '.$l->ref.' taux = taux du produit ('.$p->tva_tx.')',
                abs((float) $l->tva_tx - (float) $p->tva_tx) < 0.001, true);
        }
    }
    // 5. le total du document est la somme de ses lignes
    check($nom.' : total HT = somme des lignes', abs($sHT - (float) $obj->total_ht) < 0.011, true);
    check($nom.' : total TVA = somme des lignes', abs($sTVA - (float) $obj->total_tva) < 0.011, true);
    check($nom.' : total TTC = somme des lignes', abs($sTTC - (float) $obj->total_ttc) < 0.011, true);
    check($nom.' : total HT+TVA = TTC',
        abs(((float) $obj->total_ht + (float) $obj->total_tva) - (float) $obj->total_ttc) < 0.011, true);
}

$taux = tauxProposes($db);
printf("taux proposés par le formulaire : %s\n", implode(' | ', $taux));

// Deux produits : un à taux réduit, un à taux normal — c'est le passage d'un taux à l'autre
// qui a cassé.
$produits = array();
foreach (array('5.5', '20') as $t) {
    $r = $db->query("SELECT rowid FROM ".MAIN_DB_PREFIX."product
        WHERE ABS(tva_tx - ".((float) $t).") < 0.01 AND fk_product_type = 0 AND tosell = 1 AND price > 0
        ORDER BY rowid LIMIT 1");
    $o = $r ? $db->fetch_object($r) : null;
    if ($o) { $p = new Product($db); $p->fetch((int) $o->rowid); $produits[$t] = $p; }
}
if (count($produits) < 2) {
    echo "ARRÊT : il faut un produit à 5,5 % et un à 20 % en base pour que ce test prouve quelque chose.\n";
    exit(1);
}
foreach ($produits as $t => $p) { printf("produit à %s%% : %s (%s) prix %s\n", $t, $p->ref, substr($p->label, 0, 28), $p->price); }

$db->begin();

// --- Un client de test, créé puis annulé avec le reste
$soc = new Societe($db);
$soc->name = 'ZZ Test chaine de vente '.dol_print_date(dol_now(), '%H%M%S');
$soc->client = 1;
$soc->status = 1;
$soc->country_id = $mysoc->country_id;
$soc->email = 'zz-test@recette.local';
// Le module de codification exige un code client : la méthode le pose sur l'objet.
$soc->get_codeclient($soc, 0);
// Le module de codification comptable de l'instance (sfycustom) n'est pas chargé en CLI :
// on pose un code de test, que la validation réclame.
$soc->code_compta_client = '411ZZTEST';
$socid = $soc->create($user);
if ($socid <= 0) {
    echo "ARRÊT : création du tiers impossible : ".$soc->error.' '.json_encode($soc->errors)."\n";
    $db->rollback(); exit(1);
}

etape('1. Devis');
$propal = new Propal($db);
$propal->socid = $socid;
$propal->date = dol_now();
$propal->duree_validite = 30;
$pid = $propal->create($user);
check('le devis est créé', $pid > 0, true);
if ($pid > 0) {
    foreach ($produits as $t => $p) {
        $propal->addline('Ligne '.$p->ref, $p->price, 2, $p->tva_tx, 0, 0, $p->id, 0, 'HT', 0, 0, 0, -1, 0, 0, 0, 0, 0, '', 0, 0, null, 0, '', 0, 100);
    }
    $propal->fetch($pid);
    check('le devis porte 2 lignes', count($propal->lines), 2);
    controleDocument($db, $propal, 'devis', $taux);
}

etape('2. Devis → Commande');
$cmd = new Commande($db);
$ok = ($pid > 0) ? $cmd->createFromProposal($propal, $user) : -1;
check('la commande est créée depuis le devis', $ok > 0, true);
if ($ok > 0) {
    $cmd->fetch($cmd->id);
    check('la commande reprend les 2 lignes', count($cmd->lines), 2);
    check('le total TTC est identique au devis', abs((float) $cmd->total_ttc - (float) $propal->total_ttc) < 0.011, true);
    controleDocument($db, $cmd, 'commande', $taux);
    // Les taux sont repris sans altération, ligne à ligne
    foreach ($cmd->lines as $i => $l) {
        check('commande : ligne '.$i.' même taux que le devis',
            abs((float) $l->tva_tx - (float) $propal->lines[$i]->tva_tx) < 0.001, true);
    }
}

etape('3. Commande → Facture');
$fac = new Facture($db);
$okf = ($ok > 0) ? $fac->createFromOrder($cmd, $user) : -1;
check('la facture est créée depuis la commande', $okf > 0, true);
if ($okf > 0) {
    $fac->fetch($fac->id);
    check('la facture reprend les 2 lignes', count($fac->lines), 2);
    check('le total TTC est identique à la commande', abs((float) $fac->total_ttc - (float) $cmd->total_ttc) < 0.011, true);
    controleDocument($db, $fac, 'facture', $taux);
    foreach ($fac->lines as $i => $l) {
        check('facture : ligne '.$i.' même taux que la commande',
            abs((float) $l->tva_tx - (float) $cmd->lines[$i]->tva_tx) < 0.001, true);
    }
    // La ventilation par taux doit retomber sur le total de TVA
    $parTaux = array();
    foreach ($fac->lines as $l) { $k = (string) price2num($l->tva_tx); $parTaux[$k] = ($parTaux[$k] ?? 0) + (float) $l->total_tva; }
    check('facture : la ventilation par taux couvre toute la TVA',
        abs(array_sum($parTaux) - (float) $fac->total_tva) < 0.011, true);
    check('facture : deux taux distincts présents', count($parTaux), 2);
}

etape('4. Paiement');
if ($okf > 0) {
    $fac->validate($user);
    $fac->fetch($fac->id);
    check('la facture est validée', (int) $fac->statut, 1);
    $rbq = $db->query("SELECT id FROM ".MAIN_DB_PREFIX."c_paiement WHERE active = 1 ORDER BY id LIMIT 1");
    $mode = $rbq ? (int) $db->fetch_object($rbq)->id : 0;
    $rbk = $db->query("SELECT rowid FROM ".MAIN_DB_PREFIX."bank_account WHERE clos = 0 ORDER BY rowid LIMIT 1");
    $compte = $rbk ? (int) $db->fetch_object($rbk)->rowid : 0;
    $pai = new Paiement($db);
    $pai->datepaye = dol_now();
    $pai->amounts = array($fac->id => (float) $fac->total_ttc);
    $pai->paiementid = $mode;
    $idp = $pai->create($user, 0);
    check('le paiement du solde est enregistré', $idp > 0, true);
    if ($idp > 0 && $compte > 0) { $pai->addPaymentToBank($user, 'payment', '(Test)', $compte, '', ''); }
    $fac->fetch($fac->id);
    check('la facture passe à payée', (int) $fac->paye, 1);
    check('le montant payé égale le TTC',
        abs((float) $fac->getSommePaiement() - (float) $fac->total_ttc) < 0.011, true);
}

$db->rollback();
echo "\n(transaction annulée : aucune donnée conservée)\n";
printf("\n%d contrôle(s) passé(s), %d en échec\n", $oks, $fails);
exit($fails ? 1 : 0);
