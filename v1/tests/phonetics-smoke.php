<?php
require_once dirname(__DIR__) . '/phonetics.php';

$cases = array(
    'same consonant / that time' => array(array('that', 'time'), 'cc_identical'),
    'same consonant / red dress' => array(array('red', 'dress'), 'cc_identical'),
    'same sound, different spelling / look cool' => array(array('look', 'cool'), 'cc_same_sound'),
    'same sound, different spelling / quite tall' => array(array('quite', 'tall'), 'cc_same_sound'),
    'same sound, different spelling / nice sofa' => array(array('nice', 'sofa'), 'cc_same_sound'),
    'similar consonants / cheese sandwich' => array(array('cheese', 'sandwich'), 'cc_similar'),
    'similar consonants / breathe through' => array(array('breathe', 'through'), 'cc_similar'),
    'similar consonants / need two' => array(array('need', 'two'), 'cc_similar'),
    'similar consonants / dark green' => array(array('dark', 'green'), 'cc_similar'),
    'similar consonants / sleep better' => array(array('sleep', 'better'), 'cc_similar'),
    'similar consonants / enough vests' => array(array('enough', 'vests'), 'cc_similar'),
    'affricate exception / each choice' => array(array('each', 'choice'), 'affricate'),
    'affricate exception / orange juice' => array(array('orange', 'juice'), 'affricate'),
    'consonant + vowel / when Anna' => array(array('when', 'anna'), 'consonant_vowel'),
    'vowel + vowel / two apples' => array(array('two', 'apples'), 'vowel_vowel'),
    'vowel + vowel / he asked' => array(array('he', 'asked'), 'vowel_vowel')
);

$failed = 0;
foreach ($cases as $label => $case) {
    $flags = detectPhonetics($case[0]);
    $passed = !empty($flags[$case[1]]);
    echo ($passed ? 'PASS' : 'FAIL') . ' — ' . $label . PHP_EOL;
    if (!$passed) {
        $failed++;
    }
}
echo count($cases) . ' cases; ' . $failed . ' failures.' . PHP_EOL;
exit($failed === 0 ? 0 : 1);
