<?php

// In-process simulation harness for MCTS/self-play.
// Keeps Talishar rule/card logic intact while bypassing file/SHMOP/DB I/O.
// Usage (CLI): php SimHarness.php --gamestate /path/to/gamestate.txt --max-actions 500

if (!function_exists('IsTalisharSimMode')) {
  function IsTalisharSimMode(): bool {
    return !empty($GLOBALS['TalisharSimulationMode']);
  }
}

if (!function_exists('TalisharSimEnable')) {
  function TalisharSimEnable(): void {
    $GLOBALS['TalisharSimulationMode'] = true;
    $GLOBALS['TalisharSimCache'] = [];
    $GLOBALS['TalisharSimGamestateCache'] = [];
    $GLOBALS['TalisharSimLog'] = [];
    $GLOBALS['skipWriteGamestate'] = false;
  }
}

if (!function_exists('TalisharSimDisable')) {
  function TalisharSimDisable(): void {
    $GLOBALS['TalisharSimulationMode'] = false;
  }
}

if (!function_exists('TalisharSimSetGamestate')) {
  function TalisharSimSetGamestate(string $gamestate): void {
    $GLOBALS['SimGamestateString'] = $gamestate;
    $GLOBALS['lastWrittenGamestate'] = $gamestate;
  }
}

if (!function_exists('ParseGamestateString')) {
  // Parses a gamestate string into Talishar's global state variables.
  // This mirrors ParseGamestate()'s parsing logic but takes the content directly.
  function ParseGamestateString(string $gamestateContentRaw, bool $parseHistoricalStats = true): void {
    global $gameName, $playerHealths;
    global $p1Hand, $p1Deck, $p1CharEquip, $p1Resources, $p1Arsenal, $p1Items, $p1Auras, $p1Discard, $p1Pitch, $p1Banish;
    global $p1ClassState, $p1CharacterEffects, $p1Soul, $p1CardStats, $p1TurnStats, $p1Allies, $p1Permanents, $p1Settings;
    global $p2Hand, $p2Deck, $p2CharEquip, $p2Resources, $p2Arsenal, $p2Items, $p2Auras, $p2Discard, $p2Pitch, $p2Banish;
    global $p2ClassState, $p2CharacterEffects, $p2Soul, $p2CardStats, $p2TurnStats, $p2Allies, $p2Permanents, $p2Settings;
    global $p1CardTurnLog, $p2CardTurnLog, $p1LifeHistory, $p2LifeHistory, $p1ArcaneDamageDealt, $p2ArcaneDamageDealt;
    global $p1ContractsCompleted, $p2ContractsCompleted, $p1CardsDisrupted, $p2CardsDisrupted;
    global $p1AllyDamagePrevented, $p2AllyDamagePrevented, $p1CreatedCardStats, $p2CreatedCardStats;
    global $landmarks, $winner, $firstPlayer, $currentPlayer, $currentTurn, $turn, $actionPoints, $combatChain, $combatChainState;
    global $currentTurnEffects, $currentTurnEffectsFromCombat, $nextTurnEffects, $decisionQueue, $dqVars, $dqState;
    global $layers, $layerPriority, $mainPlayer, $defPlayer, $lastPlayed, $chainLinks, $chainLinkSummary, $p1Key, $p2Key;
    global $permanentUniqueIDCounter, $inGameStatus, $animations, $currentPlayerActivity;
    global $p1TotalTime, $p2TotalTime, $lastUpdateTime, $events, $EffectContext;
    global $mainPlayerGamestateStillBuilt, $mpgBuiltFor, $myStateBuiltFor, $playerID;
    global $p1Inventory, $p2Inventory, $p1IsAI, $p2IsAI, $AIHasInfiniteHP, $attackQueue, $practiceDummyWeaponPower;
    global $p1TurnCount, $p2TurnCount, $handInstanceIDs;

    $mainPlayerGamestateStillBuilt = 0;
    $mpgBuiltFor = -1;
    $myStateBuiltFor = -1;

    $gamestateContent = preg_split("/\r\n|\n|\r/", $gamestateContentRaw);
    $gamestateLineCount = count($gamestateContent);
    if ($gamestateLineCount < 60) {
      throw new RuntimeException("Gamestate too short: $gamestateLineCount lines");
    }

    $playerHealths = GetStringArray($gamestateContent[0]); // 1
    //Player 1
    $p1Hand = GetStringArray($gamestateContent[1]); // 2
    $p1Deck = GetStringArray($gamestateContent[2]); // 3
    $p1CharEquip = GetStringArray($gamestateContent[3]); // 4
    $p1CharEquip = NormalizeLegacyCharacterState($p1CharEquip);
    $p1Resources = GetStringArray($gamestateContent[4]); // 5
    $p1Arsenal = GetStringArray($gamestateContent[5]); // 6
    $p1Items = GetStringArray($gamestateContent[6]); // 7
    $p1Auras = GetStringArray($gamestateContent[7]); // 8
    $p1Discard = GetStringArray($gamestateContent[8]); // 9
    $p1Pitch = GetStringArray($gamestateContent[9]); // 10
    $p1Banish = GetStringArray($gamestateContent[10]); // 11
    $p1ClassState = ClassStateFromString($gamestateContent[11]); // 12
    $p1CharacterEffects = GetStringArray($gamestateContent[12]); // 13
    $p1Soul = GetStringArray($gamestateContent[13]); // 14
    $p1CardStats = trim($gamestateContent[14]); // 15
    $p1TurnStats = trim($gamestateContent[15]); // 16
    $p1Allies = GetStringArray($gamestateContent[16]); // 17
    $p1Permanents = GetStringArray($gamestateContent[17]); // 18
    $p1Settings = GetStringArray($gamestateContent[18]); // 19

    //Player 2
    $p2Hand = GetStringArray($gamestateContent[19]); // 20
    $p2Deck = GetStringArray($gamestateContent[20]); // 21
    $p2CharEquip = GetStringArray($gamestateContent[21]); // 22
    $p2CharEquip = NormalizeLegacyCharacterState($p2CharEquip);
    $p2Resources = GetStringArray($gamestateContent[22]); // 23
    $p2Arsenal = GetStringArray($gamestateContent[23]); // 24
    $p2Items = GetStringArray($gamestateContent[24]); // 25
    $p2Auras = GetStringArray($gamestateContent[25]); // 26
    $p2Discard = GetStringArray($gamestateContent[26]); // 27
    $p2Pitch = GetStringArray($gamestateContent[27]); // 28
    $p2Banish = GetStringArray($gamestateContent[28]); // 29
    $p2ClassState = ClassStateFromString($gamestateContent[29]); // 30
    $p2CharacterEffects = GetStringArray($gamestateContent[30]); // 31
    $p2Soul = GetStringArray($gamestateContent[31]); // 32
    $p2CardStats = trim($gamestateContent[32]); // 33
    $p2TurnStats = trim($gamestateContent[33]); // 34
    $p2Allies = GetStringArray($gamestateContent[34]); // 35
    $p2Permanents = GetStringArray($gamestateContent[35]); // 36
    $p2Settings = GetStringArray($gamestateContent[36]); // 37

    $landmarks = GetStringArray($gamestateContent[37]);
    $winner = trim($gamestateContent[38]);
    $firstPlayer = trim($gamestateContent[39]);
    $currentPlayer = trim($gamestateContent[40]);
    $currentTurn = trim($gamestateContent[41]);
    $turn = GetStringArray($gamestateContent[42]);
    $turn[2] ??= "";
    $actionPoints = trim($gamestateContent[43]);
    $combatChain = GetStringArray($gamestateContent[44]);
    $combatChainState = GetStringArray($gamestateContent[45]);
    $combatChainState = NormalizeCombatChainState($combatChainState);
    $currentTurnEffects = GetStringArray($gamestateContent[46]);
    $currentTurnEffectsFromCombat = GetStringArray($gamestateContent[47]);
    $nextTurnEffects = GetStringArray($gamestateContent[48]);
    $decisionQueue = GetStringArray($gamestateContent[49]);
    $dqVars = GetStringArray($gamestateContent[50]);
    $dqState = GetStringArray($gamestateContent[51]);
    $layers = GetStringArray($gamestateContent[52]);
    $layerPriority = GetStringArray($gamestateContent[53]);
    $mainPlayer = trim($gamestateContent[54]);
    $defPlayer = $mainPlayer == 1 ? 2 : 1;
    $lastPlayed = GetStringArray($gamestateContent[55]);
    $numChainLinks = isset($gamestateContent[56]) ? trim($gamestateContent[56]) : 0;
    if (!is_numeric($numChainLinks)) $numChainLinks = 0;
    $chainLinks = [];
    for ($i = 0; $i < $numChainLinks; ++$i) {
      $chainLinks[] = GetStringArray($gamestateContent[57+$i]);
    }
    $chainLinkSummary = GetStringArray($gamestateContent[57+$numChainLinks]);
    $p1Key = trim($gamestateContent[58+$numChainLinks]);
    $p2Key = trim($gamestateContent[59+$numChainLinks]);
    $permanentUniqueIDCounter = trim($gamestateContent[60+$numChainLinks]);
    $inGameStatus = trim($gamestateContent[61+$numChainLinks]); //Game status -- 0 = START, 1 = PLAY, 2 = OVER
    $animations = GetStringArray($gamestateContent[62+$numChainLinks]); //Animations
    $currentPlayerActivity = trim($gamestateContent[63+$numChainLinks]);
    $p1TotalTime = trim($gamestateContent[66+$numChainLinks] ?? 0); //Player 1 total time
    $p2TotalTime = trim($gamestateContent[67+$numChainLinks] ?? 0); //Player 2 total time
    $lastUpdateTime = trim($gamestateContent[68+$numChainLinks] ?? 0); //Last update time
    $events = GetStringArray($gamestateContent[70+$numChainLinks] ?? ""); //Events
    $EffectContext = trim($gamestateContent[71+$numChainLinks] ?? "-");
    $p1Inventory = GetStringArray($gamestateContent[72+$numChainLinks] ?? "");
    $p2Inventory = GetStringArray($gamestateContent[73+$numChainLinks] ?? "");
    $p1IsAI = trim($gamestateContent[74+$numChainLinks] ?? "0");
    $p2IsAI = trim($gamestateContent[75+$numChainLinks] ?? "0");
    $AIHasInfiniteHP = isset($gamestateContent[76+$numChainLinks]) ? trim($gamestateContent[76+$numChainLinks]) == "1" : false;
    if ($parseHistoricalStats) {
      $p1CardTurnLog = isset($gamestateContent[77+$numChainLinks]) ? trim($gamestateContent[77+$numChainLinks]) : [];
      $p2CardTurnLog = isset($gamestateContent[78+$numChainLinks]) ? trim($gamestateContent[78+$numChainLinks]) : [];
    } else {
      $p1CardTurnLog = [];
      $p2CardTurnLog = [];
    }
    $attackQueue = GetStringArray($gamestateContent[79+$numChainLinks] ?? "");
    $p1LifeHistory = json_decode($gamestateContent[80+$numChainLinks] ?? "[]", true) ?? [];
    $p2LifeHistory = json_decode($gamestateContent[81+$numChainLinks] ?? "[]", true) ?? [];
    $p1ArcaneDamageDealt = json_decode($gamestateContent[82+$numChainLinks] ?? "[]", true) ?? [];
    $p2ArcaneDamageDealt = json_decode($gamestateContent[83+$numChainLinks] ?? "[]", true) ?? [];
    $practiceDummyWeaponPower = isset($gamestateContent[84+$numChainLinks]) ? max(0, min(100, intval($gamestateContent[84+$numChainLinks]))) : 4;
    $p1TurnCount = isset($gamestateContent[85+$numChainLinks]) ? intval($gamestateContent[85+$numChainLinks]) : 0;
    $p2TurnCount = isset($gamestateContent[86+$numChainLinks]) ? intval($gamestateContent[86+$numChainLinks]) : 0;
    $p1ContractsCompleted = isset($gamestateContent[87+$numChainLinks]) ? intval($gamestateContent[87+$numChainLinks]) : 0;
    $p2ContractsCompleted = isset($gamestateContent[88+$numChainLinks]) ? intval($gamestateContent[88+$numChainLinks]) : 0;
    $p1CardsDisrupted = json_decode($gamestateContent[89+$numChainLinks] ?? "[]", true) ?? [];
    $p2CardsDisrupted = json_decode($gamestateContent[90+$numChainLinks] ?? "[]", true) ?? [];
    $handInstanceIDs = json_decode($gamestateContent[91+$numChainLinks] ?? "{}", true) ?? [];
    $p1AllyDamagePrevented = json_decode($gamestateContent[92+$numChainLinks] ?? "[]", true) ?? [];
    $p2AllyDamagePrevented = json_decode($gamestateContent[93+$numChainLinks] ?? "[]", true) ?? [];
    $p1CreatedCardStats = json_decode($gamestateContent[94+$numChainLinks] ?? "[]", true) ?? [];
    $p2CreatedCardStats = json_decode($gamestateContent[95+$numChainLinks] ?? "[]", true) ?? [];

    BuildMyGamestate($playerID ?? $currentPlayer);
  }
}

if (!function_exists('BuildGamestateString')) {
  function BuildGamestateString(): string {
    global $playerHealths;
    global $p1Hand, $p1Deck, $p1CharEquip, $p1Resources, $p1Arsenal, $p1Items, $p1Auras, $p1Discard, $p1Pitch, $p1Banish;
    global $p1ClassState, $p1CharacterEffects, $p1Soul, $p1CardStats, $p1TurnStats, $p1Allies, $p1Permanents, $p1Settings;
    global $p2Hand, $p2Deck, $p2CharEquip, $p2Resources, $p2Arsenal, $p2Items, $p2Auras, $p2Discard, $p2Pitch, $p2Banish;
    global $p2ClassState, $p2CharacterEffects, $p2Soul, $p2CardStats, $p2TurnStats, $p2Allies, $p2Permanents, $p2Settings;
    global $p1CardTurnLog, $p2CardTurnLog, $p1LifeHistory, $p2LifeHistory, $p1ArcaneDamageDealt, $p2ArcaneDamageDealt;
    global $p1ContractsCompleted, $p2ContractsCompleted, $p1CardsDisrupted, $p2CardsDisrupted;
    global $p1AllyDamagePrevented, $p2AllyDamagePrevented, $p1CreatedCardStats, $p2CreatedCardStats;
    global $landmarks, $winner, $firstPlayer, $currentPlayer, $currentTurn, $turn, $actionPoints, $combatChain, $combatChainState;
    global $currentTurnEffects, $currentTurnEffectsFromCombat, $nextTurnEffects, $decisionQueue, $dqVars, $dqState;
    global $layers, $layerPriority, $mainPlayer, $lastPlayed, $chainLinks, $chainLinkSummary, $p1Key, $p2Key;
    global $permanentUniqueIDCounter, $inGameStatus, $currentPlayerActivity;
    global $p1TotalTime, $p2TotalTime, $lastUpdateTime, $events, $EffectContext;
    global $p1Inventory, $p2Inventory, $p1IsAI, $p2IsAI, $AIHasInfiniteHP, $attackQueue, $practiceDummyWeaponPower;
    global $p1TurnCount, $p2TurnCount, $handInstanceIDs;

    $gamestateLines = [
      implode(" ", $playerHealths),
      implode(" ", $p1Hand),
      implode(" ", $p1Deck),
      implode(" ", $p1CharEquip),
      implode(" ", $p1Resources),
      implode(" ", $p1Arsenal),
      implode(" ", $p1Items),
      implode(" ", $p1Auras),
      implode(" ", $p1Discard),
      implode(" ", $p1Pitch),
      implode(" ", $p1Banish),
      ClassStateToString($p1ClassState),
      implode(" ", $p1CharacterEffects),
      implode(" ", $p1Soul),
      is_string($p1CardStats) ? $p1CardStats : implode(" ", $p1CardStats),
      is_string($p1TurnStats) ? $p1TurnStats : implode(" ", $p1TurnStats),
      implode(" ", $p1Allies),
      implode(" ", $p1Permanents),
      implode(" ", $p1Settings),
      implode(" ", $p2Hand),
      implode(" ", $p2Deck),
      implode(" ", $p2CharEquip),
      implode(" ", $p2Resources),
      implode(" ", $p2Arsenal),
      implode(" ", $p2Items),
      implode(" ", $p2Auras),
      implode(" ", $p2Discard),
      implode(" ", $p2Pitch),
      implode(" ", $p2Banish),
      ClassStateToString($p2ClassState),
      implode(" ", $p2CharacterEffects),
      implode(" ", $p2Soul),
      is_string($p2CardStats) ? $p2CardStats : implode(" ", $p2CardStats),
      is_string($p2TurnStats) ? $p2TurnStats : implode(" ", $p2TurnStats),
      implode(" ", $p2Allies),
      implode(" ", $p2Permanents),
      implode(" ", $p2Settings),
      implode(" ", $landmarks),
      $winner,
      $firstPlayer,
      $currentPlayer,
      $currentTurn,
      implode(" ", $turn),
      $actionPoints,
      implode(" ", $combatChain),
      implode(" ", $combatChainState),
      implode(" ", $currentTurnEffects),
      implode(" ", $currentTurnEffectsFromCombat),
      implode(" ", $nextTurnEffects),
      implode(" ", $decisionQueue),
      implode(" ", $dqVars),
      implode(" ", $dqState),
      implode(" ", $layers),
      implode(" ", $layerPriority),
      $mainPlayer,
      implode(" ", $lastPlayed),
      count($chainLinks),
    ];
    $chainLinksCount = count($chainLinks);
    for ($i = 0; $i < $chainLinksCount; ++$i) {
      if (isset($chainLinks[$i]) && is_array($chainLinks[$i])) $gamestateLines[] = implode(" ", $chainLinks[$i]);
      else $gamestateLines[] = "";
    }
    array_push($gamestateLines,
      implode(" ", $chainLinkSummary),
      $p1Key,
      $p2Key,
      $permanentUniqueIDCounter,
      $inGameStatus,
      "",
      $currentPlayerActivity,
      "",
      "",
      $p1TotalTime,
      $p2TotalTime,
      $lastUpdateTime,
      "",
      implode(" ", $events),
      $EffectContext,
      implode(" ", $p1Inventory),
      implode(" ", $p2Inventory),
      $p1IsAI,
      $p2IsAI,
      $AIHasInfiniteHP == "1" ? "1" : "0",
      CardTurnLogJSON($p1CardTurnLog),
      CardTurnLogJSON($p2CardTurnLog),
      implode(" ", is_array($attackQueue ?? null) ? $attackQueue : []),
      json_encode($p1LifeHistory ?? []),
      json_encode($p2LifeHistory ?? []),
      json_encode($p1ArcaneDamageDealt ?? []),
      json_encode($p2ArcaneDamageDealt ?? []),
      max(0, min(100, intval($practiceDummyWeaponPower ?? 4))),
      isset($p1TurnCount) ? intval($p1TurnCount) : "",
      isset($p2TurnCount) ? intval($p2TurnCount) : "",
      intval($p1ContractsCompleted ?? 0),
      intval($p2ContractsCompleted ?? 0),
      json_encode($p1CardsDisrupted ?? []),
      json_encode($p2CardsDisrupted ?? []),
      json_encode(UpdateHandInstanceIDs()),
      json_encode($p1AllyDamagePrevented ?? []),
      json_encode($p2AllyDamagePrevented ?? []),
      json_encode((object)($p1CreatedCardStats ?? [])),
      json_encode((object)($p2CreatedCardStats ?? []))
    );
    return implode("\r\n", $gamestateLines) . "\r\n";
  }
}

if (!function_exists('SimStateGlobalNames')) {
  function SimStateGlobalNames(): array {
    return [
      'gameName', 'playerHealths',
      'p1Hand', 'p1Deck', 'p1CharEquip', 'p1Resources', 'p1Arsenal', 'p1Items', 'p1Auras', 'p1Discard', 'p1Pitch', 'p1Banish',
      'p1ClassState', 'p1CharacterEffects', 'p1Soul', 'p1CardStats', 'p1TurnStats', 'p1Allies', 'p1Permanents', 'p1Settings',
      'p2Hand', 'p2Deck', 'p2CharEquip', 'p2Resources', 'p2Arsenal', 'p2Items', 'p2Auras', 'p2Discard', 'p2Pitch', 'p2Banish',
      'p2ClassState', 'p2CharacterEffects', 'p2Soul', 'p2CardStats', 'p2TurnStats', 'p2Allies', 'p2Permanents', 'p2Settings',
      'p1CardTurnLog', 'p2CardTurnLog', 'p1LifeHistory', 'p2LifeHistory', 'p1ArcaneDamageDealt', 'p2ArcaneDamageDealt',
      'p1ContractsCompleted', 'p2ContractsCompleted', 'p1CardsDisrupted', 'p2CardsDisrupted',
      'p1AllyDamagePrevented', 'p2AllyDamagePrevented', 'p1CreatedCardStats', 'p2CreatedCardStats',
      'landmarks', 'winner', 'firstPlayer', 'currentPlayer', 'currentTurn', 'turn', 'actionPoints', 'combatChain', 'combatChainState',
      'currentTurnEffects', 'currentTurnEffectsFromCombat', 'nextTurnEffects', 'decisionQueue', 'dqVars', 'dqState',
      'layers', 'layerPriority', 'mainPlayer', 'defPlayer', 'lastPlayed', 'chainLinks', 'chainLinkSummary', 'p1Key', 'p2Key',
      'permanentUniqueIDCounter', 'inGameStatus', 'animations', 'currentPlayerActivity',
      'p1TotalTime', 'p2TotalTime', 'lastUpdateTime', 'events', 'EffectContext',
      'mainPlayerGamestateStillBuilt', 'mpgBuiltFor', 'myStateBuiltFor', 'playerID',
      'p1Inventory', 'p2Inventory', 'p1IsAI', 'p2IsAI', 'AIHasInfiniteHP', 'attackQueue', 'practiceDummyWeaponPower',
      'p1TurnCount', 'p2TurnCount', 'handInstanceIDs',
    ];
  }
}

if (!function_exists('SimSnapshotGlobals')) {
  function SimSnapshotGlobals(): array {
    $snap = [];
    foreach (SimStateGlobalNames() as $name) {
      $snap[$name] = $GLOBALS[$name] ?? null;
    }
    return $snap;
  }
}

if (!function_exists('SimRestoreGlobals')) {
  function SimRestoreGlobals(array $snap): void {
    foreach (SimStateGlobalNames() as $name) {
      if (array_key_exists($name, $snap)) {
        $GLOBALS[$name] = $snap[$name];
      } else {
        $GLOBALS[$name] = null;
      }
    }
  }
}

if (!function_exists('SimSnapshotGamestate')) {
  function SimSnapshotGamestate(): string {
    return BuildGamestateString();
  }
}

if (!function_exists('SimLoadGamestate')) {
  function SimLoadGamestate(string $state, bool $parseHistoricalStats = false): void {
    $GLOBALS['lastWrittenGamestate'] = $state;
    ParseGamestateString($state, $parseHistoricalStats);
  }
}
