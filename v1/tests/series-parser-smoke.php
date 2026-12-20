<?php
require_once dirname(__DIR__) . '/process-series-container.php';

$root = dirname(dirname(__DIR__));
$friendsPath = $root . '/v0/series/friends/0101.html';
$friendsBrPath = $root . '/v0/series/friends/0204.html';
$friendsNoParagraphPath = $root . '/v0/series/friends/0911.html';
$friendsBrOnlyPath = $root . '/v0/series/friends/0915.html';
$himymPath = $root . '/v0/series/how/1_1_pilot-annotated.txt';

$friends = heFriendsHtmlUnits(file_get_contents($friendsPath));
$friendsBr = heFriendsHtmlUnits(file_get_contents($friendsBrPath));
$friendsNoParagraph = heFriendsHtmlUnits(file_get_contents($friendsNoParagraphPath));
$friendsBrOnly = heFriendsHtmlUnits(file_get_contents($friendsBrOnlyPath));
$himym = heHimymTextUnits(file_get_contents($himymPath));

$friendsText = implode(' ', $friends);
$himymText = implode(' ', $himym);

$checks = array(
    'Friends HTML extracts dialogue paragraphs' => count($friends) > 100,
    'Friends speaker labels are removed' => strpos($friendsText, 'Monica:') === false,
    'Friends dialogue text is retained' => strpos($friendsText, "There's nothing to tell") !== false,
    'Friends scene descriptions are removed' => strpos($friendsText, '[Scene:') === false,
    'Friends HTML with br-separated dialogue is split into units' => count($friendsBr) > 100,
    'Friends HTML without paragraph tags is extracted' => count($friendsNoParagraph) > 100,
    'Friends HTML with dialogue outside paragraph tags is extracted' => count($friendsBrOnly) > 100,
    'HIMYM annotated script extracts dialogue' => count($himym) > 100,
    'HIMYM speaker labels are removed' => strpos($himymText, 'Narrator:') === false,
    'HIMYM dialogue text is retained' => strpos($himymText, 'incredible story') !== false
);

$failed = 0;
foreach ($checks as $label => $passed) {
    echo ($passed ? 'PASS' : 'FAIL') . ' — ' . $label . PHP_EOL;
    if (!$passed) {
        $failed++;
    }
}

echo 'Friends dialogue units: ' . count($friends) . PHP_EOL;
echo 'Friends br-separated dialogue units: ' . count($friendsBr) . PHP_EOL;
echo 'Friends no-paragraph dialogue units: ' . count($friendsNoParagraph) . PHP_EOL;
echo 'Friends br-only dialogue units: ' . count($friendsBrOnly) . PHP_EOL;
echo 'HIMYM dialogue units: ' . count($himym) . PHP_EOL;
echo count($checks) . ' checks; ' . $failed . ' failures.' . PHP_EOL;
exit($failed ? 1 : 0);
