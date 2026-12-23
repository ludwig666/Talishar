<?php
// Persistent in-process worker for MCTS/self-play.
// Protocol: JSON lines on stdin -> JSON lines on stdout.
// Commands: load, snapshot, restore, step, input, pass, state, ping, quit

if (php_sapi_name() !== 'cli') { fwrite(STDERR, "CLI only\n"); exit(1); }

define('TALISHAR_SKIP_PARSE_ON_INCLUDE', true);
$GLOBALS['TalisharSimulationMode'] = true;
$GLOBALS['TalisharSimCache'] = [];
$GLOBALS['TalisharSimGamestateCache'] = [];
$GLOBALS['TalisharSimLog'] = [];

error_reporting(E_ALL & ~E_NOTICE & ~E_WARNING);

$gameName = '999999999';
$playerID = 3;
$authKey = "";
$skipWriteGamestate = false;
$isSimulation = true;
$MakeStartTurnBackup = false;
$MakeStartGameBackup = false;
$MakeHeroStartTurnBackup = false;
$filepath = sys_get_temp_dir() . '/';
$filename = $filepath . 'gamestate.txt';
$p1Key = ""; $p2Key = "";
$p1uid = "-"; $p2uid = "-"; $p1id = "-"; $p2id = "-";

require_once __DIR__ . "/SimHarness.php";
require_once __DIR__ . "/Constants.php";
require_once __DIR__ . "/WriteLog.php";
require_once __DIR__ . "/Libraries/SHMOPLibraries.php";
require_once __DIR__ . "/Libraries/CoreLibraries.php";
require_once __DIR__ . "/Libraries/ValidationLibraries.php";
require_once __DIR__ . "/ParseGamestate.php";
require_once __DIR__ . "/GameLogic.php";
require_once __DIR__ . "/GameTerms.php";
require_once __DIR__ . "/HostFiles/Redirector.php";
require_once __DIR__ . "/Libraries/StatFunctions.php";
require_once __DIR__ . "/Libraries/UILibraries.php";
require_once __DIR__ . "/Libraries/PlayerSettings.php";
require_once __DIR__ . "/Libraries/NetworkingLibraries.php";
require_once __DIR__ . "/Libraries/CacheLibraries.php";
require_once __DIR__ . "/Libraries/GameHealthLog.php";
require_once __DIR__ . "/AI/CombatDummy.php";
require_once __DIR__ . "/Libraries/HTTPLibraries.php";
require_once __DIR__ . "/Libraries/ReplayLibraries.php";
if (file_exists(__DIR__ . "/Libraries/DecisionQueueLibraries.php")) require_once __DIR__ . "/Libraries/DecisionQueueLibraries.php";
if (file_exists(__DIR__ . "/DecisionQueue/DecisionQueueEffects.php")) require_once __DIR__ . "/DecisionQueue/DecisionQueueEffects.php";
require_once __DIR__ . "/CardLogic.php";
require_once __DIR__ . "/CardDictionary.php";
require_once __DIR__ . "/CoreLogic.php";

if (!function_exists('AddRustCountersAfterTurnZero')) { function AddRustCountersAfterTurnZero() {} }
if (!function_exists('InvalidateGamestateCache')) { function InvalidateGamestateCache($gameName) {} }

function sim_state_summary(): array {
  global $winner, $currentTurn, $turn, $currentPlayer, $decisionQueue, $layers, $combatChain, $combatChainState, $playerHealths, $p1IsAI, $p2IsAI;
  return [
    'winner' => intval($winner ?? 0),
    'turn' => intval($currentTurn ?? 0),
    'phase' => $turn[0] ?? '',
    'currentPlayer' => intval($currentPlayer ?? 0),
    'dqCount' => count($decisionQueue ?? []),
    'layersCount' => count($layers ?? []),
    'combatChainCount' => count($combatChain ?? []),
    'p1Health' => intval($playerHealths[0] ?? 0),
    'p2Health' => intval($playerHealths[1] ?? 0),
    'p1IsAI' => $p1IsAI ?? '0',
    'p2IsAI' => $p2IsAI ?? '0',
  ];
}

$GLOBALS['__simSnapshots'] = $GLOBALS['__simSnapshots'] ?? [];
$GLOBALS['__simSnapshotSeq'] = $GLOBALS['__simSnapshotSeq'] ?? 0;

function sim_snapshot_store(?string $id = null): array {
  $snap = SimSnapshotGlobals();
  $id = $id ?: ('s' . (++$GLOBALS['__simSnapshotSeq']));
  $GLOBALS['__simSnapshots'][$id] = $snap;
  return ['id' => $id];
}

function sim_snapshot_restore(string $id): bool {
  if (!isset($GLOBALS['__simSnapshots'][$id])) return false;
  $snap = $GLOBALS['__simSnapshots'][$id];
  if (is_array($snap)) {
    SimRestoreGlobals($snap);
  } else {
    SimLoadGamestate($snap, false);
  }
  return true;
}

function SimIsPlayerChoiceDQ(string $cmd): bool {
  $cmd = strtoupper($cmd);
  $choiceKeywords = ['CHOOSE', 'MULTI', 'YESNO', 'BUTTONINPUT', 'INPUTCARDNAME', 'OK', 'MAY', 'PICK', 'OPT', 'SELECT', 'DECIDE'];
  foreach ($choiceKeywords as $kw) {
    if (strpos($cmd, $kw) !== false) return true;
  }
  // Some explicit ones / action windows where passing is a valid player action
  $explicit = ['PASS', 'REVERTTOBEGINNINGOFATURN', 'TAKEBACK', 'INSTANT', 'INSTANTSTEP'];
  return in_array($cmd, $explicit, true);
}

function sim_legal_actions(): array {
  global $turn, $currentPlayer, $decisionQueue, $dqVars, $layers, $combatChain, $p1Hand, $p2Hand, $p1Arsenal, $p2Arsenal, $p1CharEquip, $p2CharEquip, $dqState;
  $player = intval($currentPlayer ?? 1);
  $phase = $turn[0] ?? '';
  $actions = [];
  $isActive = function_exists('IsDecisionQueueActive') ? IsDecisionQueueActive() : (($dqState[0] ?? '0') == '1');
  // Decision queue: only treat as player-input when DQ is active and head is a choice command.
  if (count($decisionQueue ?? []) > 0 || $isActive) {
    $dqCmd = $decisionQueue[0] ?? '';
    $isChoice = $dqCmd !== '' && SimIsPlayerChoiceDQ(strval($dqCmd));
    $optionsRaw = $turn[2] ?? '';
    $options = $optionsRaw === '' ? [] : explode(',', $optionsRaw);
    $actions[] = ['type' => 'dq', 'player' => $player, 'active' => $isActive, 'isChoice' => $isChoice, 'dqCommand' => $dqCmd, 'options' => $options, 'optionsRaw' => $optionsRaw, 'turn2' => $optionsRaw];
    $kind = ($isActive && $isChoice && count($decisionQueue ?? []) > 0) ? 'decision_queue' : 'decision_queue_pending';
    return ['ok' => true, 'phase' => $phase, 'player' => $player, 'kind' => $kind, 'actions' => $actions];
  }

  // No DQ: phase-driven actions.
  $actions[] = ['type' => 'pass', 'mode' => 99, 'player' => $player];
  // Main phase: enumerate playable hand cards (mode 27) and arsenal plays (mode 5) and character/equipment abilities (mode 3/4)
  if ($phase === 'M' || $phase === 'ARS' || $phase === 'B' || $phase === 'A' || $phase === 'D' || $phase === 'P') {
    $hand = $player == 1 ? ($p1Hand ?? []) : ($p2Hand ?? []);
    $handCount = count($hand);
    $playedCardIndex = ($phase === 'P') ? intval($turn[5] ?? -1) : -1;
    $playedCardName = ($phase === 'P') ? ($turn[3] ?? '') : '';
    for ($i = 0; $i < $handCount; $i++) {
      $cardID = $hand[$i];
      if ($cardID === '' || $cardID === '-') continue;
      $restriction = null;
      $playable = false;
      if ($phase === 'P') {
        // Pitch phase: pitch any hand card except the card being played.
        $playable = !($i === $playedCardIndex && $cardID === $playedCardName);
      } else {
        if (function_exists('IsPlayable')) {
          try { $playable = IsPlayable($cardID, $phase, 'HAND', $i, $restriction, $player); } catch (Throwable $e) { $playable = false; }
        }
      }
      $actions[] = ['type' => ($phase === 'P' ? 'pitch' : 'hand'), 'mode' => 27, 'player' => $player, 'index' => $i, 'cardID' => $cardID, 'playable' => $playable, 'restriction' => $restriction];
    }
    $arsenal = $player == 1 ? ($p1Arsenal ?? []) : ($p2Arsenal ?? []);
    $arsenalCount = count($arsenal);
    $arsenalPieces = function_exists('ArsenalPieces') ? ArsenalPieces() : 1;
    for ($i = 0; $i < $arsenalCount; $i += $arsenalPieces) {
      $cardID = $arsenal[$i] ?? '';
      if ($cardID === '' || $cardID === '-') continue;
      $restriction = null;
      $playable = false;
      if (function_exists('IsPlayable')) {
        try { $playable = IsPlayable($cardID, $phase, 'ARS', $i, $restriction, $player); } catch (Throwable $e) { $playable = false; }
      }
      $actions[] = ['type' => 'arsenal', 'mode' => 5, 'player' => $player, 'index' => $i, 'cardID' => $cardID, 'playable' => $playable, 'restriction' => $restriction];
    }
    if ($phase !== 'P') {
      $char = $player == 1 ? ($p1CharEquip ?? []) : ($p2CharEquip ?? []);
      $charCount = count($char);
      $charPieces = function_exists('CharacterPieces') ? CharacterPieces() : 1;
      for ($i = 0; $i < $charCount; $i += $charPieces) {
        $cardID = $char[$i] ?? '';
        if ($cardID === '' || $cardID === '-') continue;
        $restriction = null;
        $playable = false;
        if (function_exists('IsPlayable')) {
          try { $playable = IsPlayable($cardID, $phase, 'CHAR', $i, $restriction, $player); } catch (Throwable $e) { $playable = false; }
        }
        $actions[] = ['type' => 'character_or_equip', 'mode' => 3, 'player' => $player, 'index' => $i, 'cardID' => $cardID, 'playable' => $playable, 'restriction' => $restriction];
      }
    }
  }
  $deadEnd = false;
  if ($phase === 'P') {
    $hasPitchable = false;
    foreach ($actions as $a) {
      if (($a['type'] ?? '') === 'pitch' && !empty($a['playable'])) { $hasPitchable = true; break; }
    }
    if (!$hasPitchable) $deadEnd = true;
  }
  return ['ok' => true, 'phase' => $phase, 'player' => $player, 'kind' => 'phase', 'actions' => $actions, 'dead_end' => $deadEnd];
}

function sim_auto_step(int $maxSteps = 100): array {
  global $winner, $currentTurn, $turn, $currentPlayer, $decisionQueue, $layers, $combatChain, $combatChainState, $CCS_AttackTotalDamage, $p1IsAI, $p2IsAI;
  $steps = 0;
  $initialTurn = intval($currentTurn ?? 0);
  while (($winner ?? 0) == 0 && $steps < $maxSteps) {
    $steps++;
    $prevState = ($currentTurn ?? 0) . "|" . ($turn[0] ?? '') . "|" . count($decisionQueue ?? []) . "|" . count($layers ?? []) . "|" . ($currentPlayer ?? 0) . "|" . ($combatChainState[$CCS_AttackTotalDamage] ?? 0) . "|" . count($combatChain ?? []);
    if (function_exists('ProcessMacros')) ProcessMacros();
    if (($winner ?? 0) != 0) break;
    if (($p1IsAI ?? "0") == "1" || ($p2IsAI ?? "0") == "1" || ($turn[0] ?? "") == "DUMMY") {
      if (function_exists('CombatDummyAI')) CombatDummyAI();
      if (function_exists('EncounterAI')) EncounterAI();
    }
    if (function_exists('CacheCombatResult')) CacheCombatResult();
    $newState = ($currentTurn ?? 0) . "|" . ($turn[0] ?? '') . "|" . count($decisionQueue ?? []) . "|" . count($layers ?? []) . "|" . ($currentPlayer ?? 0) . "|" . ($combatChainState[$CCS_AttackTotalDamage] ?? 0) . "|" . count($combatChain ?? []);
    if ($newState === $prevState) {
      $passPlayer = intval($currentPlayer ?? 1);
      if ($passPlayer != 1 && $passPlayer != 2) $passPlayer = 1;
      if (function_exists('PassInput')) {
        PassInput(false);
      } else {
        ProcessInput($passPlayer, 99, "", "-", 0, "", true, "");
      }
      $afterPass = ($currentTurn ?? 0) . "|" . ($turn[0] ?? '') . "|" . count($decisionQueue ?? []) . "|" . count($layers ?? []) . "|" . ($currentPlayer ?? 0) . "|" . ($combatChainState[$CCS_AttackTotalDamage] ?? 0) . "|" . count($combatChain ?? []);
      if ($afterPass === $prevState) break;
    }
    // Cheap cycle detection key (avoid full gamestate string build).
    $h = ($currentTurn ?? 0) . "|" . ($turn[0] ?? '') . "|" . count($decisionQueue ?? []) . "|" . count($layers ?? []) . "|" . intval($GLOBALS['currentPlayer'] ?? 0) . "|" . ($combatChainState[$CCS_AttackTotalDamage] ?? 0) . "|" . count($combatChain ?? []) . "|" . intval($playerHealths[0] ?? 0) . "|" . intval($playerHealths[1] ?? 0);
    if (isset($seen[$h])) { $repeats++; if ($repeats > 3) { $steps++; /*count*/ break; } }
    else { $seen[$h] = 1; if (count($seen) > 5000) { $seen = array_slice($seen, -2000, null, true); } }
  }
  $GLOBALS['lastWrittenGamestate'] = BuildGamestateString();
  $GLOBALS['SimGamestateString'] = $GLOBALS['lastWrittenGamestate'];
  $stopped = ($winner ?? 0) != 0 ? 'winner' : ($steps >= $maxSteps ? 'max_steps' : (($repeats > 3) ? 'cycle' : 'no_progress'));
  return [
    'steps' => $steps,
    'initialTurn' => $initialTurn,
    'stopped_reason' => ($winner ?? 0) != 0 ? 'winner' : ($steps >= $maxSteps ? 'max_steps' : 'no_progress'),
    'state' => sim_state_summary(),
  ];
}

function sim_apply_action(array $action): array {
  global $currentPlayer, $decisionQueue;
  $GLOBALS['__dqSteps'] = 0;
  $GLOBALS['__dqGuardTriggered'] = false;
  $player = intval($action['player'] ?? ($currentPlayer ?? 1));
  $type = strval($action['type'] ?? '');
  if ($type === '__process_dq__' || $type === 'process_dq') {
    ob_start();
    if (function_exists('IsDecisionQueueActive') && IsDecisionQueueActive() && function_exists('ContinueDecisionQueue')) {
      ContinueDecisionQueue('');
    } elseif (function_exists('ProcessDecisionQueue')) {
      ProcessDecisionQueue();
    } elseif (function_exists('ContinueDecisionQueue')) {
      ContinueDecisionQueue('');
    }
    $out = ob_get_clean();
    return ['ok'=>true,'applied'=>'process_dq','stdout'=>$out];
  }
  if ($type === 'dq') {
    $option = strval($action['chosen'] ?? '');
    ob_start();
    $result = ProcessInput($player, 23, $option, "-", 0, "", true, "");
    $out = ob_get_clean();
    return ['ok'=>true,'applied'=>'dq','option'=>$option,'stdout'=>$out];
  }
  $mode = intval($action['mode'] ?? 99);
  $index = strval($action['index'] ?? '');
  $cardID = strval($action['cardID'] ?? '-');
  if ($type === 'pass' || $mode === 99) {
    ob_start();
    if (function_exists('PassInput')) PassInput(false); else ProcessInput($player, 99, "", "-", 0, "", true, "");
    $out = ob_get_clean();
    return ['ok'=>true,'applied'=>'pass','stdout'=>$out];
  }
  ob_start();
  if (in_array($mode, [3,5,27], true)) {
    $result = ProcessInput($player, $mode, "", $index, 0, "", true, "");
  } else {
    $result = ProcessInput($player, $mode, $index, $cardID, 0, "", true, "");
  }
  $out = ob_get_clean();
  return ['ok'=>true,'applied'=>'input','mode'=>$mode,'index'=>$index,'cardID'=>$cardID,'stdout'=>$out];
}

function sim_state_key(): string {
  global $winner, $currentTurn, $turn, $currentPlayer, $decisionQueue, $layers, $combatChain, $combatChainState, $CCS_AttackTotalDamage, $playerHealths;
  return ($currentTurn ?? 0) . "|" . ($turn[0] ?? '') . "|" . count($decisionQueue ?? []) . "|" . count($layers ?? []) . "|" . intval($currentPlayer ?? 0)
    . "|" . ($combatChainState[$CCS_AttackTotalDamage] ?? 0) . "|" . count($combatChain ?? [])
    . "|" . ($winner ?? 0) . "|" . intval($playerHealths[0] ?? 0) . "|" . intval($playerHealths[1] ?? 0)
    . "|" . count($GLOBALS['p1Hand'] ?? []) . "|" . count($GLOBALS['p2Hand'] ?? [])
    . "|" . count($GLOBALS['p1Deck'] ?? []) . "|" . count($GLOBALS['p2Deck'] ?? [])
    . "|" . count($GLOBALS['p1Arsenal'] ?? []) . "|" . count($GLOBALS['p2Arsenal'] ?? [])
    . "|" . intval($GLOBALS['actionPoints'] ?? 0) . "|" . intval($GLOBALS['mainPlayer'] ?? 0);
}

function sim_random_playout(int $maxSteps = 2000, ?int $seed = null): array {
  global $winner, $currentTurn, $turn, $decisionQueue, $layers, $combatChain, $combatChainState, $CCS_AttackTotalDamage;
  if ($seed !== null) mt_srand($seed);
  $steps = 0;
  $actionsTaken = 0;
  $initialTurn = intval($currentTurn ?? 0);
  $seen = [];
  $repeats = 0;
  $deadEnds = 0;
  while (($winner ?? 0) == 0 && $steps < $maxSteps) {
    $steps++;
    $prevState = ($currentTurn ?? 0) . "|" . ($turn[0] ?? '') . "|" . count($decisionQueue ?? []) . "|" . count($layers ?? []) . "|" . intval($GLOBALS['currentPlayer'] ?? 0) . "|" . ($combatChainState[$CCS_AttackTotalDamage] ?? 0) . "|" . count($combatChain ?? []);

    // Auto-resolve macros first
    if (function_exists('ProcessMacros')) ProcessMacros();
    if (($winner ?? 0) != 0) break;

    // If DQ exists but is not waiting for player input, process it.
    if (count($decisionQueue ?? []) > 0 && function_exists('IsDecisionQueueActive') && !IsDecisionQueueActive()) {
      ob_start();
      ProcessDecisionQueue();
      ob_end_clean();
      $actionsTaken++;
      $newState = ($currentTurn ?? 0) . "|" . ($turn[0] ?? '') . "|" . count($decisionQueue ?? []) . "|" . count($layers ?? []) . "|" . intval($GLOBALS['currentPlayer'] ?? 0) . "|" . ($combatChainState[$CCS_AttackTotalDamage] ?? 0) . "|" . count($combatChain ?? []);
      if ($newState !== $prevState) {
        // Cheap cycle key; skip full BuildGamestateString() on hot path.
        continue;
      }
    }

    $legal = sim_legal_actions();
    $kind = $legal['kind'] ?? 'phase';
    $actions = $legal['actions'] ?? [];

    $candidates = [];
    if ($kind === 'decision_queue') {
      $dqCmd = strval($actions[0]['dqCommand'] ?? '');
      $opts = $actions[0]['options'] ?? [];
      $opts = array_values(array_filter($opts, fn($v) => $v !== '' && $v !== '-'));
      if (strtoupper($dqCmd) === 'INSTANT' || strtoupper($dqCmd) === 'INSTANTSTEP') {
        $candidates[] = ['type' => 'pass', 'player' => $legal['player'] ?? ($GLOBALS['currentPlayer'] ?? 1), 'mode' => 99, '__dq_pass' => true];
      } elseif (count($opts) > 0) {
        shuffle($opts);
        foreach ($opts as $pick) $candidates[] = ['type' => 'dq', 'player' => $legal['player'] ?? ($GLOBALS['currentPlayer'] ?? 1), 'chosen' => $pick];
      } else {
        $candidates[] = ['type' => 'dq', 'player' => $legal['player'] ?? ($GLOBALS['currentPlayer'] ?? 1), 'chosen' => 'Pass'];
        $candidates[] = ['type' => 'pass', 'player' => $legal['player'] ?? ($GLOBALS['currentPlayer'] ?? 1), 'mode' => 99];
      }
    } elseif ($kind === 'decision_queue_pending') {
      $GLOBALS['__dqSteps'] = 0;
      ob_start();
      if (function_exists('IsDecisionQueueActive') && IsDecisionQueueActive() && function_exists('ContinueDecisionQueue')) {
        ContinueDecisionQueue('');
      } elseif (function_exists('ProcessDecisionQueue')) {
        ProcessDecisionQueue();
      } else {
        if (function_exists('ContinueDecisionQueue')) ContinueDecisionQueue('');
      }
      ob_end_clean();
      $actionsTaken++;
      continue;
    } else {
      $playable = array_values(array_filter($actions, fn($a) => ($a['type'] ?? '') !== 'pass' && !empty($a['playable'])));
      shuffle($playable);
      foreach ($playable as $a) $candidates[] = $a;
      // In pitch phase with no pitchable cards, this is usually an unpayable action dead-end.
      $phase = $turn[0] ?? '';
      if (!($phase === 'P' && count($playable) === 0)) {
        $candidates[] = ['type' => 'pass', 'player' => $legal['player'] ?? ($GLOBALS['currentPlayer'] ?? 1), 'mode' => 99];
      }
    }

    $pre = SimSnapshotGlobals();
    $applied = false;
    $maxCandidates = min(count($candidates), 20);
    for ($ci = 0; $ci < $maxCandidates; $ci++) {
      $cand = $candidates[$ci];
      if ($ci > 0) SimRestoreGlobals($pre);
      if (!empty($cand['__dq_pass'])) {
        ob_start();
        if (function_exists('PassInput')) PassInput(false);
        else if (function_exists('ContinueDecisionQueue')) ContinueDecisionQueue('Pass');
        ob_end_clean();
      } else {
        sim_apply_action($cand);
      }
      $actionsTaken++;
      $newState = ($currentTurn ?? 0) . "|" . ($turn[0] ?? '') . "|" . count($decisionQueue ?? []) . "|" . count($layers ?? []) . "|" . intval($GLOBALS['currentPlayer'] ?? 0) . "|" . ($combatChainState[$CCS_AttackTotalDamage] ?? 0) . "|" . count($combatChain ?? []);
      if ($newState !== $prevState) {
        // Reject obvious dead-end states (e.g. P phase with no pitchable cards).
        $deadEnd = false;
        if (($turn[0] ?? '') === 'P') {
          $nextLegal = sim_legal_actions();
          $hasPitch = false;
          foreach (($nextLegal['actions'] ?? []) as $a) {
            if (($a['type'] ?? '') === 'pitch' && !empty($a['playable'])) { $hasPitch = true; break; }
          }
          if (!$hasPitch) $deadEnd = true;
        }
        if (!$deadEnd) { $applied = true; break; }
      }
    }
    if (!$applied) {
      // Dead-end (e.g. unpayable P phase). Restore pre-action state and stop this line.
      SimRestoreGlobals($pre);
      $deadEnds++;
      ob_start();
      if (function_exists('PassInput')) PassInput(false);
      else ProcessInput(intval($GLOBALS['currentPlayer'] ?? 1), 99, "", "-", 0, "", true, "");
      ob_end_clean();
      $after2 = ($currentTurn ?? 0) . "|" . ($turn[0] ?? '') . "|" . count($decisionQueue ?? []) . "|" . count($layers ?? []) . "|" . intval($GLOBALS['currentPlayer'] ?? 0) . "|" . ($combatChainState[$CCS_AttackTotalDamage] ?? 0) . "|" . count($combatChain ?? []);
      if ($after2 === $prevState) break;
    } else {
      // No full snapshot history retained; backtracking is local to candidate loop.
      // Settle auto steps after a real choice.
      if (function_exists('ProcessMacros')) { ob_start(); ProcessMacros(); ob_end_clean(); }
      if (function_exists('CacheCombatResult')) { ob_start(); CacheCombatResult(); ob_end_clean(); }
    }
    $h = sim_state_key();
    if (isset($seen[$h])) { $repeats++; if ($repeats > 3) { $steps++; /*count*/ break; } }
    else { $seen[$h] = 1; if (count($seen) > 5000) { $seen = array_slice($seen, -2000, null, true); } }
  }
  // Build final gamestate string once (not per step).
  $snap = BuildGamestateString();
  $GLOBALS['lastWrittenGamestate'] = $snap;
  $GLOBALS['SimGamestateString'] = $snap;
  $dqGuard = !empty($GLOBALS['__dqGuardTriggered']);
  $stopped = ($winner ?? 0) != 0 ? 'winner' : ($dqGuard ? 'dq_guard' : ($steps >= $maxSteps ? 'max_steps' : (($repeats > 3) ? 'cycle' : 'no_progress')));
  $debug = null;
  if ($stopped !== 'winner' && $stopped !== 'max_steps') {
    $legal = sim_legal_actions();
    $debug = [
      'turn' => $GLOBALS['turn'] ?? null,
      'dq' => $GLOBALS['decisionQueue'] ?? null,
      'dqState' => $GLOBALS['dqState'] ?? null,
      'layers' => array_slice($GLOBALS['layers'] ?? [], 0, 20),
      'combatChain' => array_slice($GLOBALS['combatChain'] ?? [], 0, 20),
      'currentPlayer' => $GLOBALS['currentPlayer'] ?? null,
      'mainPlayer' => $GLOBALS['mainPlayer'] ?? null,
      'defPlayer' => $GLOBALS['defPlayer'] ?? null,
      'legal' => $legal,
      'hand1' => $GLOBALS['p1Hand'] ?? [],
      'hand2' => $GLOBALS['p2Hand'] ?? [],
    ];
  }
  return [
    'steps' => $steps,
    'actionsTaken' => $actionsTaken,
    'initialTurn' => $initialTurn,
    'stopped_reason' => $stopped,
    'dq_guard_triggered' => $dqGuard,
    'state' => sim_state_summary(),
    'debug' => $debug,
  ];
}

$__simOut = STDOUT;
function sim_respond($payload): void {
  global $__simOut;
  $line = json_encode($payload, JSON_UNESCAPED_SLASHES) . "\n";
  if (is_resource($__simOut)) { @fwrite($__simOut, $line); @fflush($__simOut); }
  else { echo $line; flush(); }
}

register_shutdown_function(function() {
  $e = error_get_last();
  if ($e && in_array($e['type'] ?? 0, [E_ERROR, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR])) {
    fwrite(STDERR, "FATAL: {$e['message']} in {$e['file']}:{$e['line']}\n");
  }
});

function sim_handle_line(string $line): bool {
  $line = trim($line);
  if ($line === '') return true;
  $req = json_decode($line, true);
  if (!is_array($req)) { sim_respond(['ok' => false, 'error' => 'invalid_json']); return true; }
  $cmd = $req['cmd'] ?? '';
  @set_time_limit(($cmd === 'random_playout') ? 120 : 10);
  $GLOBALS['__dqSteps'] = 0;
  try {
    switch ($cmd) {
      case 'ping':
        sim_respond(['ok' => true, 'type' => 'pong']);
        break;
      case 'quit':
      case 'exit':
        sim_respond(['ok' => true, 'type' => 'bye']);
        exit(0);
      case 'load':
        $gs = $req['gamestate'] ?? '';
        if ($gs === '' && isset($req['path'])) $gs = file_get_contents($req['path']) ?: '';
        if ($gs === '') { sim_respond(['ok' => false, 'error' => 'missing_gamestate']); break; }
        $GLOBALS['TalisharSimulationMode'] = true;
        $GLOBALS['lastWrittenGamestate'] = $gs;
        ParseGamestateString($gs, !empty($req['parseStats']));
        $gameName = $req['gameName'] ?? $gameName;
        $GLOBALS['gameName'] = $gameName;
        $playerID = 3;
        sim_respond(['ok' => true, 'type' => 'loaded', 'state' => sim_state_summary()]);
        break;
      case 'snapshot':
        $snap = BuildGamestateString();
        sim_respond(['ok' => true, 'type' => 'snapshot', 'gamestate' => $snap, 'state' => sim_state_summary()]);
        break;
      case 'restore':
        $gs = $req['gamestate'] ?? '';
        if ($gs === '') { sim_respond(['ok' => false, 'error' => 'missing_gamestate']); break; }
        SimLoadGamestate($gs, !empty($req['parseStats']));
        sim_respond(['ok' => true, 'type' => 'restored', 'state' => sim_state_summary()]);
        break;
      case 'state':
        sim_respond(['ok' => true, 'type' => 'state', 'state' => sim_state_summary()]);
        break;
      case 'debug':
        $vars = [];
        foreach (['turn','decisionQueue','dqState','dqVars','layers','combatChain','currentPlayer','mainPlayer','defPlayer','p1Hand','p2Hand','p1Pitch','p2Pitch','p1Resources','p2Resources','p1Arsenal','p2Arsenal','p1CharEquip','p2CharEquip'] as $k) $vars[$k] = $GLOBALS[$k] ?? null;
        sim_respond(['ok'=>true,'type'=>'debug','vars'=>$vars]);
        break;
      case 'set_ai':
        $p = intval($req['player'] ?? 0);
        $v = strval($req['value'] ?? '1');
        if ($p == 1) $p1IsAI = $v;
        if ($p == 2) $p2IsAI = $v;
        sim_respond(['ok'=>true,'type'=>'set_ai','state'=>sim_state_summary()]);
        break;
      case 'legal_actions':
        $r = sim_legal_actions();
        $r['type'] = 'legal_actions';
        sim_respond($r);
        break;
      case 'step':
        $max = intval($req['max'] ?? 100);
        $start = microtime(true);
        $r = sim_auto_step($max);
        $r['ok'] = true;
        $r['type'] = 'step';
        $r['elapsed_sec'] = round(microtime(true) - $start, 6);
        sim_respond($r);
        break;
      case 'random_playout':
      case 'rollout':
        $max = intval($req['max'] ?? 2000);
        $seed = isset($req['seed']) ? intval($req['seed']) : null;
        $start = microtime(true);
        $GLOBALS['__dqGuardTriggered'] = false;
        $GLOBALS['__dqSteps'] = 0;
        $r = sim_random_playout($max, $seed);
        $r['ok'] = true;
        $r['type'] = $cmd;
        $r['elapsed_sec'] = round(microtime(true) - $start, 6);
        sim_respond($r);
        break;
      case 'rollouts':
        $n = max(1, intval($req['n'] ?? 1));
        $max = intval($req['max'] ?? 2000);
        $seedBase = isset($req['seed']) ? intval($req['seed']) : null;
        $start = microtime(true);
        $base = SimSnapshotGlobals();
        $results = [];
        $wins = [0=>0,1=>0,2=>0];
        for ($i = 0; $i < $n; $i++) {
          SimRestoreGlobals($base);
          $GLOBALS['__dqGuardTriggered'] = false;
          $GLOBALS['__dqSteps'] = 0;
          $seed = $seedBase === null ? null : ($seedBase + $i);
          $r = sim_random_playout($max, $seed);
          $w = intval(($r['state']['winner'] ?? 0));
          if (!isset($wins[$w])) $wins[$w] = 0;
          $wins[$w]++;
          $results[] = [
            'seed' => $seed,
            'steps' => $r['steps'] ?? null,
            'actionsTaken' => $r['actionsTaken'] ?? null,
            'stopped_reason' => $r['stopped_reason'] ?? null,
            'winner' => $w,
            'dq_guard_triggered' => !empty($r['dq_guard_triggered']),
            'turn' => $r['state']['turn'] ?? null,
            'p1Health' => $r['state']['p1Health'] ?? null,
            'p2Health' => $r['state']['p2Health'] ?? null,
          ];
        }
        SimRestoreGlobals($base);
        sim_respond([
          'ok' => true,
          'type' => 'rollouts',
          'n' => $n,
          'max' => $max,
          'elapsed_sec' => round(microtime(true) - $start, 6),
          'wins' => $wins,
          'results' => $results,
        ]);
        break;
      case 'input':
        $p = intval($req['playerID'] ?? ($currentPlayer ?? 1));
        $mode = intval($req['mode'] ?? 0);
        $buttonInput = $req['buttonInput'] ?? '';
        $cardID = $req['cardID'] ?? '';
        $chkCount = intval($req['chkCount'] ?? 0);
        $chkInput = is_array($req['chkInput'] ?? null) ? $req['chkInput'] : [];
        $inputText = $req['inputText'] ?? '';
        ob_start();
        $result = ProcessInput($p, $mode, $buttonInput, $cardID, $chkCount, $chkInput, true, $inputText);
        $out = ob_get_clean();
        $GLOBALS['lastWrittenGamestate'] = BuildGamestateString();
        $GLOBALS['SimGamestateString'] = $GLOBALS['lastWrittenGamestate'];
        sim_respond(['ok' => true, 'type' => 'input', 'result' => $result, 'stdout' => $out, 'state' => sim_state_summary()]);
        break;
      case 'pass':
        $p = intval($req['playerID'] ?? ($currentPlayer ?? 1));
        ob_start();
        if (function_exists('PassInput')) PassInput(false);
        else ProcessInput($p, 99, "", "-", 0, "", true, "");
        $out = ob_get_clean();
        $GLOBALS['lastWrittenGamestate'] = BuildGamestateString();
        $GLOBALS['SimGamestateString'] = $GLOBALS['lastWrittenGamestate'];
        sim_respond(['ok' => true, 'type' => 'pass', 'stdout' => $out, 'state' => sim_state_summary()]);
        break;
      case 'process_dq':
        ob_start();
        if (function_exists('IsDecisionQueueActive') && IsDecisionQueueActive() && function_exists('ContinueDecisionQueue')) {
          ContinueDecisionQueue('');
        } elseif (function_exists('ProcessDecisionQueue')) {
          ProcessDecisionQueue();
        } elseif (function_exists('ContinueDecisionQueue')) {
          ContinueDecisionQueue('');
        }
        $out = ob_get_clean();
        $GLOBALS['lastWrittenGamestate'] = BuildGamestateString();
        $GLOBALS['SimGamestateString'] = $GLOBALS['lastWrittenGamestate'];
        sim_respond(['ok' => true, 'type' => 'process_dq', 'stdout' => $out, 'state' => sim_state_summary()]);
        break;
      case 'pass_safe':
        // Safer pass for sim: avoid some PassInput paths that can hang in D phase.
        ob_start();
        $did = false;
        if (($turn[0] ?? '') === 'D' && ($turn[2] ?? '') === 'A' && count($decisionQueue ?? []) === 0) {
          // Defender passes with no further blocks -> begin chain link resolution.
          // Do not call ProcessDecisionQueue() in bulk (can hang); enqueue and let stepper process.
          $turn[0] = 'M';
          if (function_exists('ChainLinkBeginResolutionEffects')) ChainLinkBeginResolutionEffects();
          AddDecisionQueue('RESOLVECHAINLINK', $mainPlayer, '-');
          // process just one DQ step at a time
          if (function_exists('ProcessDecisionQueue')) ProcessDecisionQueue();
          $did = true;
        }
        if (!$did) {
          if (function_exists('PassInput')) PassInput(false);
          else ProcessInput(intval($currentPlayer ?? 1), 99, "", "-", 0, "", true, "");
        }
        $out = ob_get_clean();
        $GLOBALS['lastWrittenGamestate'] = BuildGamestateString();
        $GLOBALS['SimGamestateString'] = $GLOBALS['lastWrittenGamestate'];
        sim_respond(['ok' => true, 'type' => 'pass_safe', 'stdout' => $out, 'state' => sim_state_summary()]);
        break;
      case 'tick':
        ob_start();
        if (function_exists('ProcessMacros')) ProcessMacros();
        if (function_exists('CacheCombatResult')) CacheCombatResult();
        $out = ob_get_clean();
        $GLOBALS['lastWrittenGamestate'] = BuildGamestateString();
        $GLOBALS['SimGamestateString'] = $GLOBALS['lastWrittenGamestate'];
        sim_respond(['ok' => true, 'type' => 'tick', 'stdout' => $out, 'state' => sim_state_summary()]);
        break;
      case 'cancel_dead_end':
        ob_start();
        global $turn, $currentPlayer, $mainPlayer, $layers, $decisionQueue, $dqState, $p1Hand, $p2Hand;
        $okCancel = false;
        $phase = $turn[0] ?? '';
        $hasPitchable = false;
        $handCountDbg = 0;
        if ($phase === 'P') {
          $hand = (intval($currentPlayer ?? 1) == 1) ? ($p1Hand ?? []) : ($p2Hand ?? []);
          $handCountDbg = count($hand);
          $playedCardIndex = intval($turn[5] ?? -1);
          $playedCardName = $turn[3] ?? '';
          foreach ($hand as $i => $cardID) {
            if ($cardID === '' || $cardID === '-') continue;
            if (!($i === $playedCardIndex && $cardID === $playedCardName)) { $hasPitchable = true; break; }
          }
        }
        if ($phase === 'P' && !$hasPitchable && count($decisionQueue ?? []) === 0) {
          // Sim-only escape: cancel unpayable layer/ability to avoid dead-end.
          $layers = [];
          $decisionQueue = [];
          $dqState[0] = "0";
          $turn[0] = 'M';
          $turn[2] = '-';
          $currentPlayer = intval($mainPlayer ?? $currentPlayer ?? 1);
          $okCancel = true;
        }
        $out = ob_get_clean();
        $GLOBALS['lastWrittenGamestate'] = BuildGamestateString();
        $GLOBALS['SimGamestateString'] = $GLOBALS['lastWrittenGamestate'];
        sim_respond(['ok' => true, 'type' => 'cancel_dead_end', 'cancelled' => $okCancel, 'stdout' => $out, 'phase' => $phase, 'hasPitchable' => $hasPitchable, 'handCount' => $handCountDbg, 'dqCount' => count($decisionQueue ?? []), 'state' => sim_state_summary()]);
        break;
      case 'resolve_combat_safe':
        ob_start();
        $okResolve = false;
        if (($turn[0] ?? '') === 'D' && ($turn[2] ?? '') === 'A' && count($decisionQueue ?? []) === 0 && count($combatChain ?? []) > 0) {
          global $CCS_CombatDamageReplaced, $CCS_LinkTotalPower;
          if (function_exists('BuildMainPlayerGameState')) BuildMainPlayerGameState();
          $totalPower = 0; $totalDefense = 0; $powerModifiers = [];
          if (function_exists('EvaluateCombatChain')) EvaluateCombatChain($totalPower, $totalDefense, $powerModifiers);
          $damage = (function_exists('GetCombatChainState') && isset($CCS_CombatDamageReplaced) && GetCombatChainState($CCS_CombatDamageReplaced) == 1) ? 0 : ($totalPower - $totalDefense);
          if ($damage < 0) $damage = 0;
          // Minimal safe fallback to avoid ProcessDecisionQueue hang.
          if ($damage > 0) {
            $idx = ($defPlayer == 1) ? 0 : 1;
            if (isset($playerHealths[$idx])) $playerHealths[$idx] = intval($playerHealths[$idx]) - $damage;
          }
          if (intval($playerHealths[0] ?? 1) <= 0 && ($winner ?? 0) == 0) $winner = 2;
          if (intval($playerHealths[1] ?? 1) <= 0 && ($winner ?? 0) == 0) $winner = 1;
          $combatChain = [];
          $layers = [];
          $decisionQueue = [];
          $dqState[0] = "0";
          $turn[0] = 'M';
          $turn[2] = '-';
          $currentPlayer = $mainPlayer;
          $okResolve = true;
        }
        $out = ob_get_clean();
        $GLOBALS['lastWrittenGamestate'] = BuildGamestateString();
        $GLOBALS['SimGamestateString'] = $GLOBALS['lastWrittenGamestate'];
        sim_respond(['ok' => true, 'type' => 'resolve_combat_safe', 'resolved' => $okResolve, 'stdout' => $out, 'state' => sim_state_summary()]);
        break;
      case 'snapshot_id':
        $snap = sim_snapshot_store($req['id'] ?? null);
        sim_respond(['ok' => true, 'type' => 'snapshot_id', 'id' => $snap['id'], 'state' => sim_state_summary()]);
        break;
      case 'restore_id':
        $id = strval($req['id'] ?? '');
        $okRestore = sim_snapshot_restore($id);
        if (!$okRestore) { sim_respond(['ok'=>false,'error'=>'snapshot_not_found','id'=>$id]); break; }
        sim_respond(['ok' => true, 'type' => 'restore_id', 'id' => $id, 'state' => sim_state_summary()]);
        break;
      case 'snapshot_free':
        $id = strval($req['id'] ?? '');
        $existed = isset($GLOBALS['__simSnapshots'][$id]);
        if ($existed) unset($GLOBALS['__simSnapshots'][$id]);
        sim_respond(['ok' => true, 'type' => 'snapshot_free', 'id' => $id, 'freed' => $existed]);
        break;
      case 'snapshots_clear':
        $n = count($GLOBALS['__simSnapshots'] ?? []);
        $GLOBALS['__simSnapshots'] = [];
        sim_respond(['ok' => true, 'type' => 'snapshots_clear', 'cleared' => $n]);
        break;
      case 'act':
        $action = is_array($req['action'] ?? null) ? $req['action'] : $req;
        $applied = sim_apply_action($action);
        $includeLegal = !array_key_exists('include_legal', $req) || !empty($req['include_legal']);
        $resp = ['ok' => true, 'type' => 'act', 'applied' => $applied, 'state' => sim_state_summary()];
        if ($includeLegal) $resp['legal'] = sim_legal_actions();
        sim_respond($resp);
        break;
      case 'bench':
        $n = intval($req['n'] ?? 200);
        if ($n < 1) $n = 1;
        $gs = BuildGamestateString();
        $snap = SimSnapshotGlobals();
        $passAction = ['type' => 'pass', 'player' => intval($currentPlayer ?? 1), 'mode' => 99];
        $cand = $passAction;

        $t0 = microtime(true);
        for ($i = 0; $i < $n; $i++) { sim_legal_actions(); }
        $legalMs = (microtime(true) - $t0) * 1000 / $n;

        $t0 = microtime(true);
        for ($i = 0; $i < $n; $i++) { sim_state_summary(); }
        $stateMs = (microtime(true) - $t0) * 1000 / $n;

        $t0 = microtime(true);
        for ($i = 0; $i < $n; $i++) { BuildGamestateString(); }
        $buildMs = (microtime(true) - $t0) * 1000 / $n;

        $t0 = microtime(true);
        for ($i = 0; $i < $n; $i++) { SimLoadGamestate($gs, false); }
        $loadMs = (microtime(true) - $t0) * 1000 / $n;

        $t0 = microtime(true);
        for ($i = 0; $i < $n; $i++) { SimLoadGamestate($gs, false); sim_apply_action($passAction); }
        $loadApplyMs = (microtime(true) - $t0) * 1000 / $n;

        $t0 = microtime(true);
        for ($i = 0; $i < $n; $i++) { SimSnapshotGlobals(); }
        $snapshotGlobalsMs = (microtime(true) - $t0) * 1000 / $n;

        $t0 = microtime(true);
        for ($i = 0; $i < $n; $i++) { SimRestoreGlobals($snap); }
        $restoreGlobalsMs = (microtime(true) - $t0) * 1000 / $n;

        $t0 = microtime(true);
        for ($i = 0; $i < $n; $i++) { SimRestoreGlobals($snap); sim_apply_action($cand); }
        $restoreGlobalsApplyMs = (microtime(true) - $t0) * 1000 / $n;

        // restore original state
        SimLoadGamestate($gs, false);
        sim_respond([
          'ok' => true,
          'type' => 'bench',
          'n' => $n,
          'per_iter_ms' => [
            'sim_legal_actions' => $legalMs,
            'sim_state_summary' => $stateMs,
            'BuildGamestateString' => $buildMs,
            'SimLoadGamestate_false' => $loadMs,
            'SimLoadGamestate_plus_sim_apply_action_pass' => $loadApplyMs,
            'sim_snapshot_globals' => $snapshotGlobalsMs,
            'sim_restore_globals' => $restoreGlobalsMs,
            'restore_globals_plus_apply' => $restoreGlobalsApplyMs,
          ],
          'state' => sim_state_summary(),
        ]);
        break;
      case 'observe':
        $includeLegal = !array_key_exists('include_legal', $req) || !empty($req['include_legal']);
        $resp = ['ok' => true, 'type' => 'observe', 'state' => sim_state_summary()];
        if ($includeLegal) $resp['legal'] = sim_legal_actions();
        sim_respond($resp);
        break;
      default:
        sim_respond(['ok' => false, 'error' => 'unknown_cmd', 'cmd' => $cmd]);
    }
  } catch (Throwable $e) {
    sim_respond(['ok' => false, 'error' => $e->getMessage(), 'error_type' => get_class($e), 'file' => $e->getFile(), 'line' => $e->getLine(), 'cmd' => $cmd]);
  }
  return $cmd !== 'quit';
}

function sim_serve_stream($in, $out): void {
  global $__simOut;
  $__simOut = $out;
  sim_respond(['ok' => true, 'type' => 'ready']);
  while (($line = fgets($in)) !== false) {
    if (!sim_handle_line($line)) break;
  }
}

$socketPath = getenv('TALISHAR_SIM_SOCKET') ?: null;
$_argv = $argv ?? ($_SERVER['argv'] ?? []);
$_argc = $argc ?? ($_SERVER['argc'] ?? count($_argv));
for ($i = 1; $i < $_argc; $i++) {
  if (($_argv[$i] ?? '') === '--socket' && isset($_argv[$i+1])) { $socketPath = $_argv[$i+1]; $i++; }
}
if ($socketPath) {
  @unlink($socketPath);
  $server = stream_socket_server('unix://' . $socketPath, $errno, $errstr);
  if (!$server) { fwrite(STDERR, "socket listen failed: $errstr\n"); exit(1); }
  @chmod($socketPath, 0666);
  while (($conn = @stream_socket_accept($server, -1)) !== false) {
    sim_serve_stream($conn, $conn);
    @fclose($conn);
    global $__simOut; $__simOut = STDOUT;
  }
  @fclose($server);
  @unlink($socketPath);
} else {
  sim_serve_stream(STDIN, STDOUT);
}
