<?php
/**
 * Test della logica pura di OpenPAStateTools::resolveStateChanges (regole di cambio stato).
 * Non richiede il kernel eZ.
 *
 * Run:
 *   php extension/openpa/tests/test_changestate_resolve.php
 *   docker run --rm -v "$PWD":/app -w /app php:7.2-cli php tests/test_changestate_resolve.php   (dalla cartella openpa)
 */

require_once __DIR__ . '/../classes/openpastatetools.php';

$failures = 0;
$assert = function ($label, $actual, $expected) use (&$failures) {
    if ($actual === $expected) {
        echo "ok   $label\n";
        return;
    }
    $failures++;
    echo "FAIL $label\n     atteso: " . var_export($expected, true) . "\n     ottenuto: " . var_export($actual, true) . "\n";
};

// gruppo privacy (1): private=10... come in produzione: public=10, private=11
const PRIVACY = 1, PUBLIC_ = 10, PRIVATE_ = 11;
// gruppo concorso (2): nuovo=20, in_atto=21, concluso=22
const CONCORSO = 2, NUOVO = 20, IN_ATTO = 21, CONCLUSO = 22;

$rule = function ($identifier, $current, $destination, $group, $pass) {
    return array(
        'identifier' => $identifier,
        'current' => $current,
        'destination' => $destination,
        'destination_group' => $group,
        'conditions' => function () use ($pass) { return $pass; },
    );
};

// regole predefinite delle notizie (installer changestate/default.yml)
$articleRules = function ($published, $deadLine) use ($rule) {
    return array(
        $rule('set_public_by_published', PRIVATE_, PUBLIC_, PRIVACY, $published),
        $rule('set_private_by_dead_line', PUBLIC_, PRIVATE_, PRIVACY, $deadLine),
    );
};

// --- il caso che produceva 20.000 BAN a giro ---
$assert('notizia scaduta e già privata: nessuna modifica (prima: pubblica e poi privata a ogni giro)',
    OpenPAStateTools::resolveStateChanges(array(PRIVACY => PRIVATE_), $articleRules(true, true)), array());

$assert('notizia scaduta ancora pubblica: diventa privata',
    OpenPAStateTools::resolveStateChanges(array(PRIVACY => PUBLIC_), $articleRules(true, true)),
    array(PRIVACY => array('state_id' => PRIVATE_, 'rule' => 'set_private_by_dead_line')));

$assert('notizia pubblicata, senza scadenza, ancora privata: diventa pubblica',
    OpenPAStateTools::resolveStateChanges(array(PRIVACY => PRIVATE_), $articleRules(true, false)),
    array(PRIVACY => array('state_id' => PUBLIC_, 'rule' => 'set_public_by_published')));

$assert('notizia pubblicata e già pubblica, non scaduta: nessuna modifica',
    OpenPAStateTools::resolveStateChanges(array(PRIVACY => PUBLIC_), $articleRules(true, false)), array());

$assert('notizia con pubblicazione futura e privata: nessuna modifica',
    OpenPAStateTools::resolveStateChanges(array(PRIVACY => PRIVATE_), $articleRules(false, false)), array());

// --- regole in catena: restano valide (nuovo -> in_atto -> concluso nello stesso giro) ---
$concorsoRules = array(
    $rule('set_concorso_in_atto', NUOVO, IN_ATTO, CONCORSO, true),
    $rule('set_concorso_concluso', IN_ATTO, CONCLUSO, CONCORSO, true),
);
$assert('catena di regole: si scrive solo lo stato finale',
    OpenPAStateTools::resolveStateChanges(array(PRIVACY => PUBLIC_, CONCORSO => NUOVO), $concorsoRules),
    array(CONCORSO => array('state_id' => CONCLUSO, 'rule' => 'set_concorso_concluso')));

// --- gruppi diversi indipendenti ---
$assert('due gruppi cambiano nello stesso giro',
    OpenPAStateTools::resolveStateChanges(array(PRIVACY => PUBLIC_, CONCORSO => NUOVO), array(
        $rule('set_private_by_dead_line', PUBLIC_, PRIVATE_, PRIVACY, true),
        $rule('set_concorso_in_atto', NUOVO, IN_ATTO, CONCORSO, true),
    )),
    array(
        PRIVACY => array('state_id' => PRIVATE_, 'rule' => 'set_private_by_dead_line'),
        CONCORSO => array('state_id' => IN_ATTO, 'rule' => 'set_concorso_in_atto'),
    ));

// --- stato corrente '*' (null): la regola vale da qualunque stato ---
$assert('regola da qualunque stato',
    OpenPAStateTools::resolveStateChanges(array(PRIVACY => PUBLIC_), array($rule('forza_privato', null, PRIVATE_, PRIVACY, true))),
    array(PRIVACY => array('state_id' => PRIVATE_, 'rule' => 'forza_privato')));

// --- le condizioni si valutano solo quando lo stato lo richiede ---
$called = 0;
$counting = array(
    'identifier' => 'set_public_by_published', 'current' => PRIVATE_, 'destination' => PUBLIC_,
    'destination_group' => PRIVACY, 'conditions' => function () use (&$called) { $called++; return true; },
);
OpenPAStateTools::resolveStateChanges(array(PRIVACY => PUBLIC_), array($counting));
$assert('condizioni non valutate se lo stato corrente non corrisponde', $called, 0);

echo $failures === 0 ? "\nTutti i test passati\n" : "\n$failures test falliti\n";
exit($failures === 0 ? 0 : 1);
