<?php
//Watch the Federal Register for FCC rules, proposed rules and notices about space, and post new ones.
//Uses the public API: https://www.federalregister.gov/developers/documentation/api/v1
//
//   php fedregmonitor.php                        normal (cron) run: posts to Mastodon and Bluesky
//   php fedregmonitor.php --dry-run [--days=N]   show what would be posted; writes and posts nothing
include 'common.inc';

$options		= getopt('', array('dry-run', 'days:'));
$dry_run		= isset($options['dry-run']);
$api_url		= "https://www.federalregister.gov/api/v1/documents.json";
$days_back		= ($dry_run && isset($options['days'])) ? max(1, (int)$options['days']) : 10; //Longer than a holiday weekend, short enough that a first run can't flood
$max_posts_per_run	= 3;
$max_attempts		= 6; //Post retries (one per hourly run) before giving up

//Matched against the title only. Summaries mention satellites in passing (C-band auctions, meeting agendas),
//while a year of real titles (Dec 2025 to Dec 2026) gave nine matches, all of them about space.
$title_terms		= array(
	'satellites?', 'space ?stations?', 'earth stations?', 'outer space', 'spacecraft', 'orbit(al|s)?',
	'(non-?)?geostationary', 'NGSO', 'GSO', 'supplemental coverage from space', 'direct-to-device', 'spaceports?',
	'launch vehicles?', 'space launch(es)?', 'rockets?', 'lunar', 'space (modernization|bureau|stuff|services?|operations?|industry|economy)',
);

if(!$dry_run)
{
	//Only one run at a time
	$lock_handle	= fopen(__DIR__.'/fedregmonitor.lock', 'c');
	if(!$lock_handle || !flock($lock_handle, LOCK_EX | LOCK_NB))
	{
		echo "Another run is still in progress. Exiting.\n";
		exit();
	}

	//Check if I'm supposed to be running
	$active_result	= mysqli_query($conn, "SELECT status_data FROM status WHERE status_item = 'active'");
	$active_row	= $active_result ? $active_result->fetch_object() : null;
	if(!$active_row || $active_row->status_data != '1')
	{
		echo "According to status.status_item.active, I am supposed to be asleep (or the status table is unreadable).  Exiting...\n";
		exit();
	}
}

echo "Checking the Federal Register for FCC space documents...\n";

try
{
	$documents	= fedreg_fetch($api_url, date('Y-m-d', strtotime("-$days_back days")));
} catch(Throwable $e)
{
	echo "ERROR: ".$e->getMessage()."\n";
	if(!$dry_run)
	{
		track_fedreg_health($conn, false, $e->getMessage());
	}
	exit(1);
}
echo count($documents)." FCC documents in the last $days_back days.\n";

if($dry_run)
{
	foreach(array_reverse($documents) as $doc)
	{
		if(fedreg_is_space($doc['title'], $title_terms))
		{
			$post	= fedreg_post_text($doc);
			echo "\n--- {$doc['publication_date']} {$doc['document_number']} (".mb_strlen($post)." characters)\n$post\n";
		}
	}
	echo "\nDry run: nothing was posted or saved.\n";
	exit();
}

track_fedreg_health($conn, true, '');
$post_count	= retry_fedreg_posts($conn, $max_posts_per_run, $max_attempts);

//The API lists newest first; post oldest first
foreach(array_reverse($documents) as $doc)
{
	if($post_count >= $max_posts_per_run)
	{
		echo "Hit max_posts_per_run ($max_posts_per_run); remaining documents will post on later runs.\n";
		break;
	}
	if(!fedreg_is_space($doc['title'], $title_terms))
	{
		continue;
	}

	$e_number	= mysqli_real_escape_string($conn, $doc['document_number']);
	$res		= mysqli_query($conn, "SELECT COUNT(*) AS c FROM fedreg_documents WHERE document_number = '$e_number'");
	if(!$res)
	{
		//Don't treat a DB failure as "new", or everything would be posted again
		sc_log_error("Federal Register monitor: dedupe query failed: ".mysqli_error($conn), array('key' => 'fedreg-db'));
		break;
	}
	if($res->fetch_object()->c >= 1)
	{
		continue;
	}

	echo "New document {$doc['document_number']}: {$doc['title']}\n";
	$e_type		= mysqli_real_escape_string($conn, mb_substr((string)$doc['type'], 0, 32));
	$e_title	= mysqli_real_escape_string($conn, $doc['title']);
	$e_date		= mysqli_real_escape_string($conn, $doc['publication_date']);
	$e_post		= mysqli_real_escape_string($conn, fedreg_post_text($doc));
	if(!mysqli_query($conn, "INSERT INTO fedreg_documents (document_number, document_type, title, publication_date, post_text)
				VALUES ('$e_number', '$e_type', '$e_title', '$e_date', '$e_post')"))
	{
		//Not recorded means it would be re-posted every run, so don't post it
		sc_log_error("Federal Register monitor: could not save a document: ".mysqli_error($conn), array('key' => 'fedreg-db'));
		break;
	}
	post_fedreg_document($conn, mysqli_insert_id($conn), $max_attempts);
	$post_count++;
}

echo "Done. $post_count posts attempted.\n";


//Get the FCC's documents published on or after $since (YYYY-MM-DD), newest first. Throws on failure.
function fedreg_fetch($api_url, $since)
{
	$query	= http_build_query(array(
		'conditions'	=> array('agencies' => array('federal-communications-commission'), 'publication_date' => array('gte' => $since)),
		'fields'	=> array('document_number', 'title', 'abstract', 'type', 'publication_date', 'comments_close_on', 'effective_on'),
		'order'		=> 'newest',
		'per_page'	=> 1000,
	));
	$query	= preg_replace('/%5B\d+%5D/', '%5B%5D', $query);	//The API wants fields[]=, not fields[0]=
	$ch	= curl_init("$api_url?$query");
	curl_setopt_array($ch, array(
		CURLOPT_RETURNTRANSFER	=> true,
		CURLOPT_FOLLOWLOCATION	=> true,
		CURLOPT_IPRESOLVE	=> CURL_IPRESOLVE_V4,	//This host has no working IPv6 route
		CURLOPT_USERAGENT	=> 'FCCSpaceWatch/1.0 (+https://deltayeet.net/)',
		CURLOPT_CONNECTTIMEOUT	=> 20,
		CURLOPT_TIMEOUT		=> 60,
	));
	$body	= curl_exec($ch);
	$code	= curl_getinfo($ch, CURLINFO_HTTP_CODE);
	$err	= curl_error($ch);
	curl_close($ch);
	$data	= is_string($body) ? json_decode($body, true) : null;
	if($code != 200 || !isset($data['count']))
	{
		throw new RuntimeException("Federal Register API failed (HTTP $code".($err ? ", $err" : '').")");
	}
	if($data['count'] == 0)
	{
		return array();	//The API leaves out "results" when there are none
	}
	if(empty($data['results'][0]['document_number']) || empty($data['results'][0]['title']) || empty($data['results'][0]['publication_date']))
	{
		throw new RuntimeException("Federal Register API answered without the expected fields (format changed?)");
	}
	return $data['results'];
}

function fedreg_is_space($title, $terms)
{
	return (bool)preg_match('~\b('.implode('|', $terms).')\b~i', (string)$title);
}

//Build a post of at most 300 characters (Bluesky's limit). Only the summary, then the title, is shortened.
function fedreg_post_text($doc)
{
	$kinds	= array('Rule' => 'FCC rule', 'Proposed Rule' => 'FCC proposed rule', 'Notice' => 'FCC notice');
	$kind	= $kinds[$doc['type'] ?? ''] ?? 'FCC document';
	$url	= "https://www.federalregister.gov/d/".$doc['document_number'];
	$dates	= '';
	if(!empty($doc['comments_close_on']))
	{
		$dates	= "Comments due ".date('M j, Y', strtotime($doc['comments_close_on']))."\n";
	} elseif(!empty($doc['effective_on']))
	{
		$dates	= "Effective ".date('M j, Y', strtotime($doc['effective_on']))."\n";
	}
	$title		= fedreg_shorten($doc['title'], 300 - mb_strlen("$kind: \n$dates$url"));
	$post		= "$kind: $title\n$dates";
	$room		= 300 - mb_strlen("$post\n$url");
	$summary	= $room >= 60 ? fedreg_shorten(fedreg_trim_opening($doc['abstract'] ?? ''), $room) : '';
	return $post.($summary !== '' ? "$summary\n" : '').$url;
}

//Drop the stock opening ("In this document, the Federal Communications Commission (Commission or we) adopts...")
//so the summary starts with what was done ("Adopts...")
function fedreg_trim_opening($text)
{
	$paren	= '(\s*\([^)]*\))?';
	$fcc	= 'the Federal Communications Commission'.$paren;
	$short	= preg_replace("~^\s*(In (this|the) document,\s*)?(we|$fcc|the [A-Z][A-Za-z ]*Bureau$paren(\s+within $fcc)?)\s+(?=[a-z])~i", '', (string)$text);
	return ucfirst((string)$short);
}

//Trim to $max characters at a word boundary
function fedreg_shorten($text, $max)
{
	$text	= trim(preg_replace('/\s+/u', ' ', html_entity_decode((string)$text, ENT_QUOTES | ENT_HTML5, 'UTF-8')));
	if(mb_strlen($text) <= $max)
	{
		return $text;
	}
	return preg_replace('/[\s,;:.]*\s\S*$/u', '', mb_substr($text, 0, $max - 4)).' ...';
}

//Post one saved document to each platform not yet done. Returns true once both are done.
function post_fedreg_document($conn, $fedreg_id, $max_attempts)
{
	$fedreg_id	= (int)$fedreg_id;
	$res	= mysqli_query($conn, "SELECT document_number, post_text, mastodon_done, bluesky_done, post_attempts FROM fedreg_documents WHERE fedreg_id = $fedreg_id");
	$row	= $res ? mysqli_fetch_assoc($res) : null;
	if(!$row)
	{
		echo "post_fedreg_document: no row for $fedreg_id\n";
		return false;
	}
	$attempts	= $row['post_attempts'] + 1;
	mysqli_query($conn, "UPDATE fedreg_documents SET post_attempts = $attempts WHERE fedreg_id = $fedreg_id");

	//Save each success at once, so a crash on the second platform can't repeat the first
	$mastodon_done	= (int)$row['mastodon_done'];
	if(!$mastodon_done && mastodon_post($row['post_text']))
	{
		$mastodon_done	= 1;
		mysqli_query($conn, "UPDATE fedreg_documents SET mastodon_done = 1 WHERE fedreg_id = $fedreg_id");
	}
	$bluesky_done	= (int)$row['bluesky_done'];
	if(!$bluesky_done && bluesky_post($row['post_text']) !== false)	//null means Bluesky isn't configured, which counts as done
	{
		$bluesky_done	= 1;
		mysqli_query($conn, "UPDATE fedreg_documents SET bluesky_done = 1 WHERE fedreg_id = $fedreg_id");
	}

	$all_done	= ($mastodon_done && $bluesky_done);
	if(!$all_done && $attempts >= $max_attempts)
	{
		sc_log_error("Federal Register monitor: giving up posting {$row['document_number']} after $attempts attempts (mastodon_done=$mastodon_done, bluesky_done=$bluesky_done)");
	}
	return $all_done;
}

//Retry documents saved by an earlier run but not fully posted. Returns how many were attempted.
function retry_fedreg_posts($conn, $max_posts, $max_attempts)
{
	$res	= mysqli_query($conn, "SELECT fedreg_id FROM fedreg_documents WHERE (mastodon_done = 0 OR bluesky_done = 0) AND post_attempts < ".(int)$max_attempts." ORDER BY fedreg_id LIMIT ".(int)$max_posts);
	$count	= 0;
	while($res && ($row = mysqli_fetch_assoc($res)))
	{
		echo "Retrying post for document {$row['fedreg_id']}\n";
		post_fedreg_document($conn, $row['fedreg_id'], $max_attempts);
		$count++;
	}
	return $count;
}

//Count consecutive failed runs (hourly); log to errors.md at 3 and then once a day.
function track_fedreg_health($conn, $ok, $error)
{
	if($ok)
	{
		mysqli_query($conn, "UPDATE status SET status_data = '0' WHERE status_item = 'fedreg_failures'");
		mysqli_query($conn, "UPDATE status SET status_data = now() WHERE status_item = 'fedreg_lastrun'");
		sc_error_cleared('fedreg-failures');
		return;
	}
	mysqli_query($conn, "UPDATE status SET status_data = CAST(status_data AS UNSIGNED) + 1 WHERE status_item = 'fedreg_failures'");
	$res	= mysqli_query($conn, "SELECT status_data FROM status WHERE status_item = 'fedreg_failures'");
	$row	= $res ? $res->fetch_object() : null;
	$fails	= $row ? (int)$row->status_data : 0;
	if($fails == 3 || ($fails > 3 && ($fails - 3) % 24 == 0))
	{
		sc_log_error("Federal Register monitor has failed $fails runs in a row. Last error: $error", array('key' => 'fedreg-failures'));
	}
}
