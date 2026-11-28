<?php

namespace AudioDidact;

/**
 * Fetches URLs supplied by users. Only http and https are allowed, and the server never connects to private,
 * loopback, link-local or otherwise reserved addresses, including after a redirect.
 */
class SafeHttp {
	const MAX_REDIRECTS = 3;
	const TIMEOUT_SECONDS = 15;

	/**
	 * Returns true when the URL uses http or https and its host resolves only to public addresses
	 *
	 * @param string $url
	 * @return bool
	 */
	public static function isAllowedURL($url){
		return static::parseAllowedURL($url) !== null;
	}

	/**
	 * Downloads the given URL and returns the body
	 *
	 * @param string $url
	 * @param int $maxBytes largest response body that will be accepted
	 * @return string
	 * @throws \RuntimeException when the URL is not allowed or the download fails
	 */
	public static function fetch($url, $maxBytes){
		for($redirects = 0; $redirects <= static::MAX_REDIRECTS; $redirects++){
			$target = static::parseAllowedURL($url);
			if($target === null){
				throw new \RuntimeException("Only public http and https URLs can be used.");
			}

			$body = "";
			$tooLarge = false;
			$ch = curl_init($url);
			curl_setopt_array($ch, [
				CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
				CURLOPT_FOLLOWLOCATION => false,
				// Connect to the address that was checked, so a second DNS lookup cannot point somewhere else
				CURLOPT_RESOLVE => [$target["host"] . ":" . $target["port"] . ":" . $target["connectIP"]],
				CURLOPT_CONNECTTIMEOUT => 5,
				CURLOPT_TIMEOUT => static::TIMEOUT_SECONDS,
				CURLOPT_USERAGENT => "AudioDidact",
				CURLOPT_HEADER => false,
				CURLOPT_WRITEFUNCTION => function($ch, $chunk) use (&$body, &$tooLarge, $maxBytes){
					if(strlen($body) + strlen($chunk) > $maxBytes){
						$tooLarge = true;

						return 0;
					}
					$body .= $chunk;

					return strlen($chunk);
				},
			]);
			$ok = curl_exec($ch);
			$status = intval(curl_getinfo($ch, CURLINFO_RESPONSE_CODE));
			$location = curl_getinfo($ch, CURLINFO_REDIRECT_URL);
			curl_close($ch);

			if($tooLarge){
				throw new \RuntimeException("The file at that URL is too large.");
			}
			if($ok === false){
				throw new \RuntimeException("Unable to download that URL.");
			}
			if($status >= 300 && $status < 400 && !empty($location)){
				$url = $location;
				continue;
			}
			if($status < 200 || $status >= 300){
				throw new \RuntimeException("Unable to download that URL.");
			}

			return $body;
		}

		throw new \RuntimeException("That URL redirected too many times.");
	}

	/**
	 * @param string $url
	 * @return array|null host, port and the IP address to connect to, or null when the URL is not allowed
	 */
	private static function parseAllowedURL($url){
		$parts = parse_url((string) $url);
		if(!is_array($parts) || empty($parts["scheme"]) || empty($parts["host"])){
			return null;
		}
		$scheme = mb_strtolower($parts["scheme"]);
		if($scheme !== "http" && $scheme !== "https"){
			return null;
		}
		$host = mb_strtolower($parts["host"]);
		$port = isset($parts["port"]) ? intval($parts["port"]) : ($scheme === "https" ? 443 : 80);

		$ips = static::resolve(trim($host, "[]"));
		if(count($ips) === 0){
			return null;
		}
		foreach($ips as $ip){
			if(!static::isPublicIP($ip)){
				return null;
			}
		}
		$connectIP = mb_strpos($ips[0], ":") !== false ? "[" . $ips[0] . "]" : $ips[0];

		return ["host" => $host, "port" => $port, "connectIP" => $connectIP];
	}

	/**
	 * @param string $host
	 * @return string[] every IPv4 and IPv6 address the host resolves to
	 */
	private static function resolve($host){
		if(filter_var($host, FILTER_VALIDATE_IP)){
			return [$host];
		}
		$ips = @gethostbynamel($host) ?: [];
		$records = @dns_get_record($host, DNS_AAAA);
		if(is_array($records)){
			foreach($records as $record){
				if(isset($record["ipv6"])){
					$ips[] = $record["ipv6"];
				}
			}
		}

		return array_values(array_unique($ips));
	}

	/**
	 * @param string $ip
	 * @return bool true when the address is publicly routable
	 */
	public static function isPublicIP($ip){
		$flags = FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE;
		if(defined("FILTER_FLAG_GLOBAL_RANGE")){
			$flags |= FILTER_FLAG_GLOBAL_RANGE;
		}
		if(filter_var($ip, FILTER_VALIDATE_IP, $flags) === false){
			return false;
		}
		// Ranges PHP's filter lets through, but which can reach internal addresses (IPv6 translation and tunnels)
		// or are never valid destinations (multicast, deprecated site-local)
		foreach(static::BLOCKED_RANGES as $range){
			if(static::inRange($ip, $range)){
				return false;
			}
		}

		return true;
	}

	const BLOCKED_RANGES = [
		"64:ff9b::/96",   // NAT64
		"64:ff9b:1::/48", // local-use NAT64
		"2002::/16",      // 6to4
		"fec0::/10",      // site-local (deprecated)
		"ff00::/8",       // IPv6 multicast
		"224.0.0.0/4",    // IPv4 multicast
		"::/96",          // IPv4-compatible IPv6 (e.g. ::7f00:1 is 127.0.0.1)
		"::ffff:0:0/96",  // IPv4-mapped IPv6, in any notation
		"::ffff:0:0:0/96", // IPv4-translated IPv6 (e.g. ::ffff:0:7f00:1)
	];

	/**
	 * @param string $ip
	 * @param string $cidr
	 * @return bool true if the address is inside the CIDR range (same address family only)
	 */
	private static function inRange($ip, $cidr){
		list($network, $bits) = explode("/", $cidr);
		$ipBytes = @inet_pton($ip);
		$networkBytes = @inet_pton($network);
		if($ipBytes === false || $networkBytes === false || strlen($ipBytes) !== strlen($networkBytes)){
			return false;
		}
		$bits = intval($bits);
		$fullBytes = intdiv($bits, 8);
		if(substr($ipBytes, 0, $fullBytes) !== substr($networkBytes, 0, $fullBytes)){
			return false;
		}
		$remaining = $bits % 8;
		if($remaining === 0){
			return true;
		}
		$mask = (0xFF << (8 - $remaining)) & 0xFF;

		return (ord($ipBytes[$fullBytes]) & $mask) === (ord($networkBytes[$fullBytes]) & $mask);
	}
}
