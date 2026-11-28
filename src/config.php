<?php
date_default_timezone_set('UTC');
mb_internal_encoding("UTF-8");

require_once __DIR__ . '/vendor/autoload.php';
spl_autoload_register(function($class){
	$classes = explode("\\", $class);
	$class = end($classes);
	if(file_exists(__DIR__ . '/' . $class . ".php")){
		require_once __DIR__ . '/' . $class . '.php';
	}
	else if(file_exists(__DIR__ . '/classes/' . $class . ".php")){
		require_once __DIR__ . '/classes/' . $class . '.php';
	}
	else if(file_exists(__DIR__ . '/classes/DB/' . $class . ".php")){
		require_once __DIR__ . '/classes/DB/' . $class . '.php';
	}
	else if(file_exists(__DIR__ . '/SupportedSites/' . $class . ".php")){
		require_once __DIR__ . '/SupportedSites/' . $class . '.php';
	}
	else if(file_exists(__DIR__ . '/Feeds/' . $class . ".php")){
		require_once __DIR__ . '/Feeds/' . $class . '.php';
	}
});

$configFile = __DIR__ . '/config.yml';
$configFile2 = __DIR__ . '/../config.yml';
if(!file_exists($configFile)){
	if(file_exists($configFile2)){
		$configFile = $configFile2;
	}
	else{
		die("Unable to load config.yml. Please check that the config file is located in the right place.");
	}
}
define("CONFIG_FILE", $configFile);

function ymlOrEnvParse($configFile, $environmentVariablePrefix = "AD_"){
	$yaml = new Symfony\Component\Yaml\Parser();
	$ymlConfig = $yaml->parse(file_get_contents($configFile));

	$configVariableNames = [
		"API_KEYS_GOOGLE" => ["name" => "api-keys_google", "type" => "string"],
		"DOWNLOAD_DIRECTORY" => ["name" => "download-directory", "type" => "string"],
		"FORCE_HTTPS" => ["name" => "force-https", "type" => "boolean"],
		"BASE_URL" => ["name" => "base-url", "type" => "string"],
		"EMAIL_FROM" => ["name" => "email_from", "type" => "string"],
		"EMAIL_ENABLED" => ["name" => "email_enabled", "type" => "boolean"],
		"DATABASE_DRIVER" => ["name" => "database_driver", "type" => "string"],
		"DATABASE_ALWAYS_CHECK" => ["name" => "database_always-check", "type" => "boolean"],
		"DATABASE_CONNECTION_STRING" => ["name" => "database_connection-string", "type" => "string"],
		"DATABASE_USER" => ["name" => "database_user", "type" => "string"],
		"DATABASE_PASSWORD" => ["name" => "database_password", "type" => "string"],
		"DATABASE_DATABASE_NAME" => ["name" => "database_database-name", "type" => "string"]
	];

	foreach($configVariableNames as $k => $v){
		$k = $environmentVariablePrefix . $k;
		$kk = explode("_", $v["name"]);
		$e = getenv($k);
		if($e !== false){
			if($v["type"] == "boolean"){
				$e = mb_strtolower($e) == "true";
			}
			$ymlConfig = \AudioDidact\GlobalFunctions::deepSetDictionaryValues($ymlConfig, $kk, $e);
		}
	}
	return $ymlConfig;
}

$ymlConfig = ymlOrEnvParse($configFile);

define("FORCE_HTTPS", $ymlConfig["force-https"]);
define("SESSION_COOKIE_SECURE", \AudioDidact\GlobalFunctions::is_ssl());
define("GOOGLE_API_KEY", $ymlConfig["api-keys"]["google"]);
define("DOWNLOAD_PATH", $ymlConfig["download-directory"]);
define("EMAIL_FROM", $ymlConfig["email"]["from"]);
define("EMAIL_ENABLED", $ymlConfig["email"]["enabled"]);

/**
 * Parses the base-url setting: the public address of this install, such as https://podcasts.example.com/ or
 * https://example.com/audiodidact/. Every absolute URL (feeds, email links, cookies) comes from this setting and
 * never from the request's Host header, which the client controls.
 *
 * @param string $baseURL
 * @return array|null ["url" => normalized URL ending in "/", "subdir" => path below the host ending in "/" or ""]
 */
function parseBaseURL($baseURL){
	$parts = parse_url(trim((string) $baseURL));
	if(!is_array($parts) || empty($parts["host"]) || empty($parts["scheme"])){
		return null;
	}
	$scheme = mb_strtolower($parts["scheme"]);
	if($scheme !== "http" && $scheme !== "https"){
		return null;
	}
	$path = trim(isset($parts["path"]) ? $parts["path"] : "", "/");
	$subdir = $path === "" ? "" : $path . "/";
	$port = isset($parts["port"]) ? ":" . $parts["port"] : "";

	return ["url" => $scheme . "://" . mb_strtolower($parts["host"]) . $port . "/" . $subdir, "subdir" => $subdir];
}

$baseURL = parseBaseURL(isset($ymlConfig["base-url"]) ? $ymlConfig["base-url"] : "");
if($baseURL === null){
	$message = "AudioDidact is not configured: set base-url in config.yml (or the AD_BASE_URL environment variable) "
		. "to this site's public address, for example https://podcasts.example.com/";
	error_log($message);
	http_response_code(500);
	echo $message . "\n";
	exit(1);
}
define("SUBDIR", $baseURL["subdir"]);
define("LOCAL_URL", $baseURL["url"]);

// Fix for commandline running
if(php_sapi_name() === "cli"){
	if(!isset($_SERVER["REQUEST_URI"])){
		$_SERVER["REQUEST_URI"] = "";
	}
	if(!isset($_SERVER["HTTPS"])){
		$_SERVER["HTTPS"] = "on";
	}
}

$dbData = $ymlConfig["database"];
switch(strtolower($dbData["driver"])){
	case("mysql"):
		define("CHOSEN_DAL", "\\AudioDidact\\DB\\MySQLDAL");
		define("DB_USER", $dbData["user"]);
		define("DB_PASSWORD", $dbData["password"]);
		define("PDO_STR", $dbData["connection-string"]);
		break;
	case("sqlite"):
		define("CHOSEN_DAL", "\\AudioDidact\\DB\\SQLite");
		define("PDO_STR", $dbData["connection-string"]);
		break;
	case("mongodb"):
		define("CHOSEN_DAL", "\\AudioDidact\\DB\\MongoDBDAL");
		define("DB_DATABASE", $dbData["database-name"]);
		define("PDO_STR", $dbData["connection-string"]);
		break;
	default:
		throw new \Exception("Unknown database driver!");
}

//
//
// Do not manually modify below this line
//
//
/** Defines if a database validation is necessary */
if(!empty($ymlConfig["database"]["always-check"])){
	define("CHECK_REQUIRED", $ymlConfig["database"]["always-check"]);
}
else{
	define("CHECK_REQUIRED", true);
}
