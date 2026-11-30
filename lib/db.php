<?php
require_once __DIR__ . '/auth.php';

// Talks to the database AS THE LOGGED-IN PERSON, so the database rules keep each couple private.
function rest(string $method, string $path, ?array $body, string $jwt, array $extra = []): array {
  return sb_curl($method, $path, $body, array_merge(
    ['apikey: ' . env('SUPABASE_ANON_KEY'), 'Authorization: Bearer ' . $jwt], $extra));
}

// The six chapters, in the order they appear in the book
const SECTIONS = [
  'love-jar' => [
    'title' => 'The Love Jar', 'img' => 'toc-row-1.jpg',
    'add' => 'Drop a note in the jar', 'ph' => 'a little love note for each other…',
    'empty' => 'The jar is waiting for its first note ♥',
  ],
  'our-journey' => [
    'title' => 'Our Journey', 'img' => 'toc-row-2.jpg',
    'add' => 'Add a memory', 'ph' => 'a moment worth remembering…',
    'empty' => 'No memories here yet. Start the journey together ♥',
  ],
  'our-prayers' => [
    'title' => 'Our Prayers', 'img' => 'toc-row-3.jpg',
    'add' => 'Write a prayer', 'ph' => 'what are you praying for, together?…',
    'empty' => 'Write your first prayer together ♥',
  ],
  'our-little-plans' => [
    'title' => 'Our Little Plans', 'img' => 'toc-row-4.jpg',
    'add' => 'Add a plan', 'ph' => 'a small plan for the two of you…',
    'empty' => 'No plans yet. Dream a little ♥',
  ],
  'bucket-list' => [
    'title' => 'Bucket List', 'img' => 'toc-row-5.jpg',
    'add' => 'Add to the list', 'ph' => 'something to do together…',
    'empty' => 'The list is empty. What will you do first? ♥',
  ],
  'questions-to-ask' => [
    'title' => 'Questions to Ask', 'img' => 'toc-row-6.jpg',
    'add' => 'Add a question', 'ph' => 'a question to ask each other…',
    'empty' => 'No questions yet. Ask away ♥',
  ],
];

function when(string $iso): string {
  try {
    $d = new DateTime($iso);
    $d->setTimezone(new DateTimeZone('Asia/Manila'));
    return $d->format('M j, Y · g:i A');
  } catch (Exception $e) { return ''; }
}