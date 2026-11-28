<?php

namespace AudioDidact;

require_once __DIR__ . '/../header.php';

class GlobalFunctions {

	/**
	 * Convert number of seconds into hours, minutes and seconds
	 * and return an array containing those values
	 *
	 * @param integer $inputSeconds Number of seconds to parse
	 * @return array
	 */
	public static function secondsToTime($inputSeconds){
		$conversion = ["second" => ["second" => 1],
			"minute" => ["second" => 60],
			"hour" => ["minute" => 60],
			"day" => ["hour" => 24],
			"week" => ["day" => 7],
			"month" => ["week" => 4],
			"year" => ["day" => 365]];

		return static::modularUnitExpansion($inputSeconds, $conversion);
	}

	public static function modularUnitExpansion($value, $conversionTable){
		$baseUnit = "";
		$newConversion = [];
		foreach($conversionTable as $unit => $convertArr){
			if(array_key_exists($unit, $convertArr) && $convertArr[$unit] == 1){
				$baseUnit = $unit;
			}
			foreach($convertArr as $conversionUnit => $conversionFactor){
				$conversionTable[$unit][$baseUnit] = $conversionTable[$conversionUnit][$baseUnit] * $conversionFactor;
				$newConversion[$unit] = $conversionTable[$conversionUnit][$baseUnit] * $conversionFactor;
			}
		}

		// Reverse sort so that the largest units are iterated through first
		arsort($newConversion);

		$remainingUnits = $value;
		$outputArray = [];
		foreach($newConversion as $unit => $conversionFactor){
			$val = intval(floor($remainingUnits / $conversionFactor));
			if($val > 0){
				$outputArray[$unit] = $val;
			}
			$remainingUnits = $remainingUnits % $conversionFactor;
		}

		return $outputArray;
	}

	/**
	 * Deletes all session variables and the session cookies
	 */
	public static function clearSession(){
		$params = session_get_cookie_params();
		setcookie(session_name(), '', time() - 42000,
			$params["path"], $params["domain"],
			$params["secure"], $params["httponly"]
		);
		session_destroy();
		session_write_close();
	}

	/**
	 * Sets the CHECK_REQUIRED flag in the config file
	 *
	 * @param bool $checkRequired
	 */
	public static function setCheckRequired($checkRequired){
		$currentConfig = file_get_contents(__DIR__ . '/../config.php');
		$newConfig = preg_replace("/define\(\"CHECK_REQUIRED\",\s+(true|false)\)/", "define(\"CHECK_REQUIRED\", $checkRequired)", $currentConfig);
		file_put_contents(__DIR__ . '/../config.php', $newConfig);
	}

	public static function SRIChecksum($input){
		$hash = hash('sha256', $input, true);
		$hashBase64 = base64_encode($hash);

		return "sha256-$hashBase64";
	}

	public static function userLogIn(User $user){
		$_SESSION["loggedIn"] = true;
		$_SESSION["user"] = $user;
	}

	public static function userLogOut(){
		$_SESSION["loggedIn"] = false;
		unset($_SESSION["user"]);
		static::clearSession();
	}

	public static function userIsLoggedIn(){
		return (isset($_SESSION["loggedIn"])
			&& $_SESSION["loggedIn"]
			&& isset($_SESSION["user"])
			&& $_SESSION["user"] != null);
	}

	public static function is_ssl(){
		return !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] != 'off';
	}

	public static function file_get_contents_no_verify($url){
		$options = ["ssl" => [
				"verify_peer" => false,
				"verify_peer_name" => false,
			]];
		return file_get_contents($url, false, stream_context_create($options));
	}

	/**
	 * Returns Pug (Jade) rendered HTML for a given view and options
	 *
	 * @param $view string Name of Pug view to be rendered
	 * @param $title string Title of the webpage
	 * @param array $options Additional options needed to render the view
	 * @param bool $prettyPrint If prettyPrint is false, all HTML is on a single line
	 * @return string Pug generated HTML
	 */
	public static function generatePug($view, $title, $options = [], $prettyPrint = false){
		$verified = true;

		$csrfToken = isset($_COOKIE["AD_CSRF"]) ? $_COOKIE["AD_CSRF"] : "";
		$initialOptions = [
			'title' => $title,
			'subdir' => SUBDIR,
			'loggedIn' => "false",
			'localurl' => LOCAL_URL,
			'emailEnabled' => EMAIL_ENABLED,
			'csrf' => $csrfToken
		];

		if(static::userIsLoggedIn()){
			$initialOptions["loggedIn"] = "true";
			/** @var User $user */
			$user = $_SESSION["user"];
			$userData = ["privateFeed" => $user->isPrivateFeed(), "fName" => $user->getFname(), "lName" => $user->getLname(),
				"gender" => $user->getGender(), "webID" => $user->getWebID(), "username" => $user->getUsername(),
				"email" => $user->getEmail(), "feedLength" => $user->getFeedLength(), "feedDetails" => $user->getFeedDetails()
			];
			if(!$user->isEmailVerified()){
				$verified = false;
			}

			$initialOptions["user"] = $userData;
		}

		$initialOptions["verified"] = $verified;

		// Allow overwriting keys, but log the problem
		$overWrittenKeys = array_intersect_key($initialOptions, $options);
		if(count($overWrittenKeys) > 0){
			error_log("You are overwriting " . count($overWrittenKeys) . " keys in the Pug options! "
				. implode(", ", array_keys($overWrittenKeys)));
		}

		$options = array_merge($initialOptions, $options);

		$pug = new \Pug\Pug(['pretty' => $prettyPrint, 'strict' => true, "expressionLanguage" => "js",
			"cache" => getcwd() . "/pug-cache", "upToDateCheck" => true,
		]);

		/*
		 * Pug-php 3 is significantly slower than previous versions for the first render.
		 * Using native pug is faster for the first render, but when caching is enabled,
		 * the php version becomes faster for subsequent renders.
		 *
		 * To use native pug add the following to the Pug constructor options array
		 * "pugjs" => true, 'localsJsonFile' => true,
		 */

		return $pug->renderFile($view, $options);
	}

	/**
	 * Returns the correct plural or singular form of the given word
	 *
	 * @param $word String singular form of the word
	 * @param $num int number of things the word is referring to
	 * @return string correct form of the given word for the input number
	 */
	public static function pluralize($word, $num){
		$vowels = ["a", "e", "i", "o", "u"];
		$lastCharExceptions = ["s", "o", "x"];
		$lastTwoCharExceptions = ["sh", "ch"];
		if($num == 1){
			return $word;
		}
		$lastChar = mb_substr($word, -1, 1);
		$lastTwoChars = mb_substr($word, -2, 2);
		if($lastChar == "y" && !in_array(mb_substr($word, -2, 1), $vowels, true)){
			return mb_substr($word, 0, mb_strlen($word) - 1) . "ies";
		}
		else if(in_array($lastChar, $lastCharExceptions, true)
			|| in_array($lastTwoChars, $lastTwoCharExceptions, true)){
			return $word . "es";
		}
		else{
			return $word . "s";
		}
	}

	public static function arrayToCommaSeparatedString($list){
		$frontOfList = array_slice($list, 0, -1);
		$lastElement = array_slice($list, -1, 1);

		$prependConjunction = "";
		if(count($frontOfList) > 0){
			$prependConjunction = " and ";
			if(count($frontOfList) > 1){
				$prependConjunction = "," . $prependConjunction;
			}
		}

		return implode(", ", $frontOfList) . $prependConjunction . (count($lastElement) == 0 ? "" : $lastElement[0]);
	}

	public static function mb_str_split($string){
		return preg_split('/(?<!^)(?!$)/u', $string);
	}

	/**
	 * Makes a new DAL class based on values in config.php
	 *
	 * @return \AudioDidact\DB\DAL
	 */
	public static function getDAL(){
		$myDalClass = CHOSEN_DAL;

		return new $myDalClass(PDO_STR);
	}

	/**
	 * Sets the value of a dictionary subkey to $value.
	 *
	 * @param $dict array the dictionary that will have it's subkey set to $value.
	 * @param $keyHierarchy array the array of keys to set. To set something in the form of $array["a"]["b"]["c"],
	 * set $keyHierarchy to ["a","b","c"]
	 * @param $value mixed the value that will be added to the dictionary
	 * @return mixed the dictionary with the new value set
	 */
	public static function deepSetDictionaryValues($dict, $keyHierarchy, $value){
		$o = &$dict;
		for($i = 0; $i < count($keyHierarchy) - 1; $i++){
			$subKeyAtI = $keyHierarchy[$i];
			if(array_key_exists($subKeyAtI, $o)){
				$o = &$o[$subKeyAtI];
			}
			else{
				$o[$subKeyAtI] = [];
				$o = &$o[$subKeyAtI];
			}
		}

		$o[$keyHierarchy[count($keyHierarchy) - 1]] = $value;

		return $dict;
	}

	public static function verifySameOriginHeader(){
		// One of HTTP_ORIGIN or HTTP_REFERER must exist to be a proper request
		$source = !empty($_SERVER["HTTP_ORIGIN"]) ? $_SERVER["HTTP_ORIGIN"]
			: (!empty($_SERVER["HTTP_REFERER"]) ? $_SERVER["HTTP_REFERER"] : null);
		if($source === null){
			return false;
		}

		return static::isSameHost($source, LOCAL_URL);
	}

	/**
	 * Returns true when both URLs point at the same host (and the same port, when both URLs name one).
	 * The scheme is not compared so that deployments behind a TLS-terminating proxy keep working.
	 *
	 * @param string $url
	 * @param string $expected
	 * @return bool
	 */
	public static function isSameHost($url, $expected){
		$a = parse_url((string) $url);
		$b = parse_url((string) $expected);
		if(!is_array($a) || !is_array($b) || empty($a["host"]) || empty($b["host"])){
			return false;
		}
		if(mb_strtolower($a["host"]) !== mb_strtolower($b["host"])){
			return false;
		}
		if(isset($a["port"]) && isset($b["port"]) && intval($a["port"]) !== intval($b["port"])){
			return false;
		}

		return true;
	}

	/**
	 * Splits a request path into lowercase segments, relative to the folder AudioDidact is installed in. Only a
	 * leading folder is removed, so a path segment that merely contains the folder name is left alone.
	 *
	 * @param string $requestURI e.g. "/audio/user/claudio/feed/?x=1"
	 * @param string $subdir install folder from base-url, e.g. "audio/" or ""
	 * @return array non-empty segments, keyed by position starting at 1 (e.g. [1 => "user", 2 => "claudio"])
	 */
	public static function requestPathSegments($requestURI, $subdir){
		$path = mb_strtolower((string) parse_url((string) $requestURI, PHP_URL_PATH));
		$prefix = "/" . mb_strtolower((string) $subdir);
		if($subdir !== "" && mb_strpos($path . "/", $prefix) === 0){
			$path = "/" . mb_substr($path, mb_strlen($prefix));
		}

		return array_filter(explode("/", $path), function($segment){
			return $segment !== "";
		});
	}

	/**
	 * Replacement for the deprecated FILTER_SANITIZE_STRING filter: removes tags and NUL bytes and encodes quotes.
	 *
	 * @param string $value
	 * @return string
	 */
	public static function sanitizeString($value){
		$value = strip_tags(str_replace("\0", "", (string) $value));

		return str_replace(["'", '"'], ["&#39;", "&#34;"], $value);
	}

	/**
	 * Converts plain text (such as an episode description from YouTube or a manual upload) into safe HTML.
	 * All text is escaped, http(s) URLs become links, and line breaks are kept.
	 *
	 * @param string $text
	 * @param bool $newTab true to open links in a new tab
	 * @return string HTML
	 */
	public static function textToSafeHTML($text, $newTab = true){
		// Manual uploads used to be stored HTML-entity encoded; decode first so that both old and new
		// descriptions display the same. Everything is escaped again below.
		$text = html_entity_decode((string) $text, ENT_QUOTES | ENT_HTML5, "UTF-8");
		$parts = preg_split('~(https?://[^\s<>"\'`]+)~iu', $text, -1, PREG_SPLIT_DELIM_CAPTURE);
		if($parts === false){
			return nl2br(static::escapeHTML($text));
		}

		$html = "";
		foreach($parts as $i => $part){
			if($i % 2 === 0){
				$html .= static::escapeHTML($part);
				continue;
			}
			// Trailing punctuation belongs to the sentence, not the link
			$trailing = "";
			if(preg_match('~[.,;:!?]+$~u', $part, $matches)){
				$trailing = $matches[0];
				$part = mb_substr($part, 0, mb_strlen($part) - mb_strlen($trailing));
			}
			$url = static::escapeHTML($part);
			$html .= '<a href="' . $url . '" rel="noopener noreferrer nofollow"' . ($newTab ? ' target="_blank"' : '') . '>'
				. $url . '</a>' . static::escapeHTML($trailing);
		}

		return nl2br($html);
	}

	/**
	 * Escapes text for use in HTML element content or a quoted attribute
	 *
	 * @param string $text
	 * @return string
	 */
	public static function escapeHTML($text){
		return htmlspecialchars((string) $text, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, "UTF-8");
	}

	/**
	 * Creates the download folder if needed and keeps its .htaccess up to date. The .htaccess only lets media and
	 * album art be served from the folder, and stops anything in it from being run as code.
	 *
	 * @param string $downloadDirectory absolute path of the download folder
	 */
	public static function ensureDownloadDirectory($downloadDirectory){
		if(!file_exists($downloadDirectory) && !@mkdir($downloadDirectory, 0775, true)){
			error_log("AudioDidact: unable to create the download folder " . $downloadDirectory);

			return;
		}
		$htaccess = $downloadDirectory . "/.htaccess";
		$expected = static::downloadDirectoryHtaccess();
		if((!file_exists($htaccess) || file_get_contents($htaccess) !== $expected)
			&& @file_put_contents($htaccess, $expected) === false){
			error_log("AudioDidact: unable to write " . $htaccess . "; media in the download folder is not protected");
		}
	}

	/**
	 * @return string contents of the .htaccess written into the download folder
	 */
	public static function downloadDirectoryHtaccess(){
		return <<<'HTACCESS'
# Generated by AudioDidact; changes are overwritten.
# Only media and album art may be served from this folder, and nothing in it may run as code.
Options -Indexes -ExecCGI
<IfModule mod_php.c>
	php_flag engine off
</IfModule>
<IfModule mod_php7.c>
	php_flag engine off
</IfModule>
Require all denied
<FilesMatch "(?i)\.(mp3|mp4|jpe?g|png)$">
	Require all granted
	<IfModule mod_headers.c>
		Header set Cache-Control "max-age=604800, public"
		Header set X-Content-Type-Options "nosniff"
	</IfModule>
</FilesMatch>

HTACCESS;
	}

	public static function randomToken($length = 32){
		if(!isset($length) || intval($length) <= 8){
			$length = 64;
		}

		if(function_exists('random_bytes')){
			return bin2hex(random_bytes($length));
		}
		if(function_exists('openssl_random_pseudo_bytes')){
			return bin2hex(openssl_random_pseudo_bytes($length));
		}
		else{
			die("No Random function exists!");
		}
	}

	public static function verifyCSRFToken(){
		if(!isset($_COOKIE["AD_CSRF"])){
			return false;
		}

		$token = "";
		if(isset($_SERVER["REQUEST_METHOD"]) && $_SERVER["REQUEST_METHOD"] === "POST"){
			$token = isset($_POST["CSRF_TOKEN"]) ? $_POST["CSRF_TOKEN"] : "";
		}
		else if(isset($_SERVER["REQUEST_METHOD"]) && $_SERVER["REQUEST_METHOD"] === "GET"){
			$token = isset($_GET["CSRF_TOKEN"]) ? $_GET["CSRF_TOKEN"] : "";
		}

		return $token === $_COOKIE["AD_CSRF"];
	}

	public static function fullVerifyCSRF(){
		return static::verifySameOriginHeader() && static::verifyCSRFToken();
	}
}
