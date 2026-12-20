<?php
/**
 * Candidate linking detector based on the examples in the Oxford Online English
 * subtitle. It is intentionally heuristic: written text is not a phonetic transcript.
 */

function startsWithVowelSound($word)
{
    $consonantExceptions = array(
        'one', 'once', 'ones', 'university', 'universal', 'unique', 'unit',
        'user', 'usual', 'europe', 'european', 'eulogy', 'ewe'
    );
    if (in_array($word, $consonantExceptions, true)) {
        return false;
    }
    if (preg_match('/^(hour|honest|honor|heir)/', $word)) {
        return true;
    }
    return (bool) preg_match('/^[aeiou]/', $word);
}

function endsWithVowelSound($word)
{
    $vowelFinalWords = array(
        'a', 'the', 'he', 'she', 'we', 'me', 'be', 'do', 'go', 'no', 'so',
        'to', 'too', 'two', 'you', 'who', 'my', 'by', 'why', 'try', 'say',
        'day', 'play', 'way', 'boy', 'toy', 'now', 'how', 'new', 'few',
        'blue', 'true', 'see', 'free', 'tree', 'three', 'key', 'hi',
        'though', 'through', 'although', 'dough'
    );
    if (in_array($word, $vowelFinalWords, true)) {
        return true;
    }
    if (preg_match('/(ee|oo|ai|ay|oy|oi|ow|ew|ue|ie)$/', $word)) {
        return true;
    }
    if (preg_match('/e$/', $word)) {
        return false;
    }
    return (bool) preg_match('/[aiouy]$/', $word);
}

function finalConsonantSound($word)
{
    $special = array(
        'cheese' => 'z',
        'please' => 'z',
        'these' => 'z',
        'those' => 'z',
        'breathe' => 'th_voiced',
        'clothe' => 'th_voiced',
        'with' => 'th_voiced',
        'enough' => 'f',
        'rough' => 'f',
        'tough' => 'f',
        'laugh' => 'f',
        'cough' => 'f',
        'each' => 'ch',
        'which' => 'ch',
        'much' => 'ch',
        'orange' => 'j',
        'large' => 'j'
    );
    if (isset($special[$word])) {
        return $special[$word];
    }
    if (preg_match('/(tch|ch)$/', $word)) {
        return 'ch';
    }
    if (preg_match('/(dge|ge)$/', $word)) {
        return 'j';
    }
    if (preg_match('/(ck|k)$/', $word)) {
        return 'k';
    }
    if (preg_match('/ph$/', $word)) {
        return 'f';
    }
    if (preg_match('/sh$/', $word)) {
        return 'sh';
    }
    if (preg_match('/th$/', $word)) {
        return in_array($word, array('with', 'breathe', 'clothe'), true) ? 'th_voiced' : 'th_voiceless';
    }
    if (preg_match('/ng$/', $word)) {
        return 'ng';
    }
    if (preg_match('/ce$/', $word)) {
        return 's';
    }
    if (preg_match('/te$/', $word)) {
        return 't';
    }
    $last = substr($word, -1);
    return array_key_exists($last, array_flip(str_split('bcdfgklmnprstvz'))) ? $last : null;
}

function initialConsonantSound($word)
{
    if (preg_match('/^(hour|honest|honor|heir)/', $word)) {
        return null;
    }
    if (in_array($word, array('one', 'once', 'university', 'unique', 'user', 'european'), true)) {
        return 'y_or_w';
    }
    if (preg_match('/^ch/', $word)) {
        return 'ch';
    }
    if (preg_match('/^sh/', $word)) {
        return 'sh';
    }
    if (preg_match('/^th/', $word)) {
        return in_array($word, array('the', 'this', 'that', 'these', 'those', 'they', 'them', 'there', 'then', 'though', 'than'), true)
            ? 'th_voiced' : 'th_voiceless';
    }
    if (preg_match('/^ph/', $word)) {
        return 'f';
    }
    if (preg_match('/^c([eiy])/', $word)) {
        return 's';
    }
    if (preg_match('/^c/', $word)) {
        return 'k';
    }
    if (preg_match('/^g([eiy])/', $word)) {
        return 'j';
    }
    if (preg_match('/^g/', $word)) {
        return 'g';
    }
    if (preg_match('/^k/', $word)) {
        return 'k';
    }
    $first = substr($word, 0, 1);
    return array_key_exists($first, array_flip(str_split('bcdfghjklmnpqrstvwxz'))) ? $first : null;
}

function isSimilarConsonantPair($left, $right)
{
    $pairs = array(
        array('s', 'z'),
        array('th_voiced', 'th_voiceless'),
        array('d', 't'),
        array('k', 'g'),
        array('p', 'b'),
        array('f', 'v')
    );
    foreach ($pairs as $pair) {
        if (($left === $pair[0] && $right === $pair[1]) ||
            ($left === $pair[1] && $right === $pair[0])) {
            return true;
        }
    }
    return false;
}

function detectPhonetics($words)
{
    $flags = array(
        'cc_identical' => 0,
        'cc_same_sound' => 0,
        'cc_similar' => 0,
        'affricate' => 0,
        'consonant_vowel' => 0,
        'vowel_vowel' => 0
    );

    for ($i = 0; $i < count($words) - 1; $i++) {
        $left = $words[$i];
        $right = $words[$i + 1];
        $endSound = finalConsonantSound($left);
        $startSound = initialConsonantSound($right);

        if (($endSound === 'ch' || $endSound === 'j') && $startSound === $endSound) {
            $flags['affricate'] = 1;
            continue;
        }

        if ($endSound !== null && $startSound !== null) {
            if ($endSound === $startSound) {
                $lastLetter = substr($left, -1);
                $firstLetter = substr($right, 0, 1);
                if ($lastLetter === $firstLetter) {
                    $flags['cc_identical'] = 1;
                } else {
                    $flags['cc_same_sound'] = 1;
                }
            } elseif (isSimilarConsonantPair($endSound, $startSound)) {
                $flags['cc_similar'] = 1;
            }
        }

        if (!endsWithVowelSound($left) && startsWithVowelSound($right)) {
            $flags['consonant_vowel'] = 1;
        } elseif (endsWithVowelSound($left) && startsWithVowelSound($right)) {
            $flags['vowel_vowel'] = 1;
        }
    }

    return $flags;
}
