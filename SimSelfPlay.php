<?php
// Minimal in-process self-play PoC.
// Runs Talishar rule engine without per-action file/SHMOP/HTTP I/O.
// Usage:
//   php SimSelfPlay.php --gamestate /abs/path/to/gamestate.txt [--max-steps 2000] [--parse-stats 0]

if (php_sapi_name() !== 'cli') { echo "CLI only\n"; exit(1); }

$opts = getopt('', ['gamestate:', 'max-steps::', 'parse-stats::', 'seed::']);
$gsPath = $opts['gamestate'] ?? '';
$maxSteps = (isset($opts['max-steps']) && $opts['max-steps'] !== false && $opts['max-steps'] !== '') ? intval($opts['max-steps']) : 2000;
$parseStats = (isset($opts['parse-stats']) && $opts['parse-stats'] !== false) ? intval($opts['parse-stats']) === 1 : false;
$seed = (isset($opts['seed']) && $opts['seed'] !== false && $opts['seed'] !== '') ? intval($opts['seed']) : null;

if ($gsPath === '' || !file_exists($gsPath)) {
  fwrite(STDERR, "Usage: php SimSelfPlay.php --gamestate /path/to/gamestate.txt [--max-steps 2000] [--seed N]\n");
  exit(2);
}

$GLOBALS['TalisharSimulationMode'] = true;
$GLOBALS['TalisharSimCache'] = [];
$GLOBALS['TalisharSimGamestateCache'] = [];
$GLOBALS['TalisharSimLog'] = [];

error_reporting(E_ALL & ~E_NOTICE & ~E_WARNING);

$raw = file_get_contents($gsPath);
if ($raw === false) { fwrite(STDERR, "Could not read gamestate\n"); exit(3); }

$filepath = rtrim(dirname($gsPath), '/') . '/';
$gameName = basename(dirname($gsPath));
if (!is_numeric($gameName)) $gameName = '999999999';
$filename = $gsPath;
$playerID = 3;
$authKey = "";
$skipWriteGamestate = false;
$isSimulation = true;
$MakeStartTurnBackup = false;
$MakeStartGameBackup = false;
$MakeHeroStartTurnBackup = false;
$p1Key = ""; $p2Key = "";
$p1uid = "-"; $p2uid = "-"; $p1id = "-"; $p2id = "-";

require_once __DIR__ . "/SimHarness.php"; // defines helpers (no top-level side effects)
require_once __DIR__ . "/Constants.php";
require_once __DIR__ . "/WriteLog.php";
require_once __DIR__ . "/Libraries/SHMOPLibraries.php";
require_once __DIR__ . "/Libraries/CoreLibraries.php";
require_once __DIR__ . "/Libraries/ValidationLibraries.php";

// ParseGamestate.php executes on include (loads from $filename). Satisfy its preconditions.
$parseGamestateHistoricalStats = $parseStats;
require_once __DIR__ . "/ParseGamestate.php";

// Ensure we are in sim mode and use the in-memory state.
$GLOBALS['TalisharSimulationMode'] = true;
$lastWrittenGamestate = $raw;
ParseGamestateString($raw, $parseStats);
$gameName = basename(dirname($gsPath));
if (!is_numeric($gameName)) $gameName = '999999999';
$playerID = 3;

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
require_once __DIR__ . "/DecisionQueue/DecisionQueueEffects.php";
require_once __DIR__ . "/CardLogic.php";
require_once __DIR__ . "/CardDictionary.php";
require_once __DIR__ . "/CoreLogic.php";

if ($seed !== null) mt_srand($seed);

// PoC stubs for optional functions that may not be loaded in this minimal harness.
if (!function_exists('AddRustCountersAfterTurnZero')) { function AddRustCountersAfterTurnZero() {} }
if (!function_exists('GamestateUpdated')) { function GamestateUpdated($gameName, $resetTimer = true) {} }
if (!function_exists('InvalidateGamestateCache')) { function InvalidateGamestateCache($gameName) {} }


$start = microtime(true);
$steps = 0;
$initialTurn = $currentTurn ?? 0;

while (($winner ?? 0) == 0 && $steps < $maxSteps) {
  $steps++;
  $prevState = ($currentTurn ?? 0) . "|" . ($turn[0] ?? '') . "|" . count($decisionQueue ?? []) . "|" . count($layers ?? []) . "|" . ($currentPlayer ?? 0) . "|" . ($combatChainState[$CCS_AttackTotalDamage] ?? 0) . "|" . count($combatChain ?? []);

  // Drive automation/AI similar to GameFinalization, but in-memory only.
  if (function_exists('ProcessMacros')) ProcessMacros();
  if (($winner ?? 0) != 0) break;
  if (($p1IsAI ?? "0") == "1" || ($p2IsAI ?? "0") == "1" || ($turn[0] ?? "") == "DUMMY") {
    if (function_exists('CombatDummyAI')) CombatDummyAI();
    if (function_exists('EncounterAI')) EncounterAI();
  }
  if (function_exists('CacheCombatResult')) CacheCombatResult();

  $newState = ($currentTurn ?? 0) . "|" . ($turn[0] ?? '') . "|" . count($decisionQueue ?? []) . "|" . count($layers ?? []) . "|" . ($currentPlayer ?? 0) . "|" . ($combatChainState[$CCS_AttackTotalDamage] ?? 0) . "|" . count($combatChain ?? []);
  if ($newState === $prevState) {
    // No progress; try a safe pass to avoid infinite loop.
    $dqCount = count($decisionQueue ?? []);
    $layersCount = count($layers ?? []);
    if ($dqCount > 0 || $layersCount > 0 || ($turn[0] ?? "") !== "OVER") {
      $passPlayer = intval($currentPlayer ?? 1);
      if ($passPlayer != 1 && $passPlayer != 2) $passPlayer = 1;
      $beforePass = $newState;
      if (function_exists('PassInput')) {
        PassInput(false);
      } else {
        ProcessInput($passPlayer, 99, "", "-", 0, "", true, "");
      }
      $afterPass = ($currentTurn ?? 0) . "|" . ($turn[0] ?? '') . "|" . count($decisionQueue ?? []) . "|" . count($layers ?? []) . "|" . ($currentPlayer ?? 0) . "|" . ($combatChainState[$CCS_AttackTotalDamage] ?? 0) . "|" . count($combatChain ?? []);
      if ($afterPass === $beforePass) break;
    } else {
      break;
    }
  }

  // Keep in-memory snapshot fresh (no disk I/O in sim mode).
  $lastWrittenGamestate = BuildGamestateString();
  $GLOBALS['SimGamestateString'] = $lastWrittenGamestate;
}

$elapsed = microtime(true) - $start;
$result = [
  'ok' => true,
  'winner' => intval($winner ?? 0),
  'steps' => $steps,
  'elapsed_sec' => round($elapsed, 4),
  'steps_per_sec' => $elapsed > 0 ? round($steps / $elapsed, 2) : null,
  'initial_turn' => intval($initialTurn),
  'final_turn' => intval($currentTurn ?? 0),
  'final_phase' => $turn[0] ?? '',
  'p1_health' => intval($playerHealths[0] ?? 0),
  'p2_health' => intval($playerHealths[1] ?? 0),
  'stopped_reason' => ($winner ?? 0) != 0 ? 'winner' : ($steps >= $maxSteps ? 'max_steps' : 'no_progress'),
];
echo json_encode($result, JSON_PRETTY_PRINT) . "\n";
