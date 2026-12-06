<?php
/** The next page of a closed column (more_cards): its cards, then the button for the page after it. Only these, no page around them. */
namespace DispatchTheme;
defined( 'ABSPATH' ) || exit;

$places  = $d['places'] ?? array();
$in_epic = $d['in_epic'] ?? false;
foreach ( $d['cards'] as $s ) {
	require __DIR__ . '/card.php';
}
$more = array( 'status' => $d['status'], 'from' => $d['from'], 'left' => $d['left'] );
require __DIR__ . '/more-button.php';
