<?php

namespace AudioDidact;

/**
 * Validates and saves album art supplied with a manual upload. The file type always comes from the image bytes,
 * never from anything the user sent, so only real JPEG and PNG files with fixed extensions are ever written.
 */
class AlbumArt {
	const MAX_BYTES = 10 * 1024 * 1024;
	const EXTENSIONS = [IMAGETYPE_JPEG => "jpg", IMAGETYPE_PNG => "png"];

	/**
	 * Returns the image bytes for the art field of a manual upload: a base64 data URI or an http(s) URL
	 *
	 * @param string $art
	 * @return string image bytes
	 * @throws \InvalidArgumentException when the value is neither a valid data URI nor an allowed URL
	 */
	public static function fromInput($art){
		$art = trim((string) $art);
		if(mb_stripos($art, "data:") === 0){
			return static::decodeDataURI($art);
		}
		if(!SafeHttp::isAllowedURL($art)){
			throw new \InvalidArgumentException("Album art must be an image file or a public http or https URL.");
		}
		try{
			return SafeHttp::fetch($art, static::MAX_BYTES);
		}
		catch(\RuntimeException $e){
			throw new \InvalidArgumentException("Unable to download the album art from that URL.");
		}
	}

	/**
	 * @param string $uri a data URI in the form data:[type];base64,[data]
	 * @return string decoded bytes
	 * @throws \InvalidArgumentException
	 */
	public static function decodeDataURI($uri){
		if(!preg_match('~^data:[^,]*;base64,(.*)$~is', (string) $uri, $matches)){
			throw new \InvalidArgumentException("Album art must be a base64 encoded image.");
		}
		if(strlen($matches[1]) > static::MAX_BYTES * 4 / 3 + 4){
			throw new \InvalidArgumentException("Album art is too large.");
		}
		$bytes = base64_decode(preg_replace('~\s+~', '', $matches[1]), true);
		if($bytes === false || $bytes === ""){
			throw new \InvalidArgumentException("Album art must be a base64 encoded image.");
		}

		return $bytes;
	}

	/**
	 * @param string $bytes
	 * @return string file extension (without a dot) matching the image's real type
	 * @throws \InvalidArgumentException when the bytes are not a JPEG or PNG image
	 */
	public static function extensionFor($bytes){
		$info = @getimagesizefromstring((string) $bytes);
		if($info === false || !isset(static::EXTENSIONS[$info[2]])){
			throw new \InvalidArgumentException("Album art must be a JPEG or PNG image.");
		}

		return static::EXTENSIONS[$info[2]];
	}

	/**
	 * Writes the image to the download folder
	 *
	 * @param string $bytes image bytes
	 * @param string $id ID of the episode the art belongs to
	 * @param string $directory folder to write to, with a trailing slash
	 * @return string filename that was written, relative to $directory
	 * @throws \InvalidArgumentException
	 */
	public static function save($bytes, $id, $directory){
		if(!preg_match('~^[A-Za-z0-9_-]+$~', (string) $id)){
			throw new \InvalidArgumentException("Invalid episode ID.");
		}
		$filename = $id . "." . static::extensionFor($bytes);
		file_put_contents($directory . $filename, $bytes);

		return $filename;
	}

	/**
	 * @return string bytes of the art used when the user does not provide any
	 */
	public static function defaultArt(){
		return file_get_contents(__DIR__ . "/../public/img/favicon/favicon-512x512.png");
	}
}
