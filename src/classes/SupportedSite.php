<?php

namespace AudioDidact\SupportedSites;

abstract class SupportedSite {
	/** @var \AudioDidact\Video local video object */
	protected $video;

	public static function supportsURL($url){
		return false;
	}

	/**
	 * Runs ffmpeg without a shell. Every argument is passed to ffmpeg as-is, so file names, IDs and URLs can never
	 * be interpreted as shell syntax.
	 *
	 * @param array $args arguments after "ffmpeg"
	 * @param string|null $logFile when given, ffmpeg's output is written to this file and the process is returned
	 * still running, so the caller can follow its progress
	 * @return array ["exitCode" => int, "output" => string], or ["process" => resource] when $logFile is given
	 * @throws \RuntimeException when ffmpeg cannot be started
	 */
	public static function runFFmpeg(array $args, $logFile = null){
		$command = array_merge(["ffmpeg", "-nostdin", "-hide_banner"], array_map("strval", $args));
		if($logFile !== null){
			$descriptors = [0 => ["pipe", "r"], 1 => ["file", $logFile, "w"], 2 => ["redirect", 1]];
		}
		else{
			$descriptors = [0 => ["pipe", "r"], 1 => ["pipe", "w"], 2 => ["redirect", 1]];
		}
		$process = proc_open($command, $descriptors, $pipes);
		if(!is_resource($process)){
			throw new \RuntimeException("Unable to start ffmpeg");
		}
		fclose($pipes[0]);
		if($logFile !== null){
			return ["process" => $process];
		}
		$output = stream_get_contents($pipes[1]);
		fclose($pipes[1]);

		return ["exitCode" => proc_close($process), "output" => (string) $output];
	}

	/**
	 * Marks a local path as a file for ffmpeg, so it is never read as an option ("-...") or a protocol ("http:...")
	 *
	 * @param string $path
	 * @return string
	 */
	public static function ffmpegFile($path){
		return "file:" . $path;
	}

	/**
	 * Get duration of media file from ffmpeg
	 *
	 * @param $file
	 * @return bool|string
	 */
	public static function getDuration($file){
		$duration = static::probeDuration($file);
		if($duration === false){
			return false;
		}

		return $duration[0] . ":" . $duration[1] . ":" . $duration[2];
	}

	/**
	 * Get duration in seconds of media file from ffmpeg
	 *
	 * @param $file
	 * @return bool|int
	 */
	public static function getDurationSeconds($file){
		$duration = static::probeDuration($file);
		if($duration === false){
			return false;
		}

		return intval($duration[2]) + (intval($duration[1]) * 60) + (intval($duration[0]) * 60 * 60);
	}

	/**
	 * @param string $file
	 * @return array|bool [hours, minutes, seconds] as two-digit strings, or false if the file has no duration
	 */
	private static function probeDuration($file){
		if(!is_file($file)){
			return false;
		}
		try{
			$dur = static::runFFmpeg(["-i", static::ffmpegFile($file)])["output"];
		}
		catch(\RuntimeException $e){
			error_log($e->getMessage());

			return false;
		}
		if(preg_match("/: Invalid /", $dur)){
			return false;
		}
		if(!preg_match("/Duration: (.{2}):(.{2}):(.{2})/", $dur, $duration)){
			return false;
		}

		return [$duration[1], $duration[2], $duration[3]];
	}

	/**
	 * Checks if all thumbnail, video, and mp3 are downloaded and have a length (ie. video or audio are not null)
	 *
	 * @param \AudioDidact\Video $vid
	 * @return bool
	 */
	public static function allDownloadedVideo(\AudioDidact\Video $vid){
		$downloadPath = DOWNLOAD_PATH . DIRECTORY_SEPARATOR;
		$downloadFilePath = $downloadPath . $vid->getFilename();
		$fullDownloadPath = $downloadFilePath . $vid->getFileExtension();

		if($vid->isIsVideo() && file_exists($fullDownloadPath) && SupportedSite::getDuration($fullDownloadPath)){
			// If only the mp4 is downloaded (and has a duration)
			$vid->setDuration(SupportedSite::getDurationSeconds($fullDownloadPath));

			return true;
		}
		else if(file_exists($downloadFilePath . ".mp3") &&
			file_exists($downloadFilePath . ".mp4") &&
			SupportedSite::getDuration($downloadFilePath . ".mp3") &&
			abs(SupportedSite::getDurationSeconds($downloadFilePath . ".mp4") - SupportedSite::getDurationSeconds
			($downloadFilePath . ".mp3")) <= 5
		){
			// Before returning true, set the duration since convert will not be run
			$vid->setDuration(SupportedSite::getDurationSeconds($fullDownloadPath));

			return true;
		}

		// If all else fails, return false
		return false;
	}

	public function allDownloaded(){
		// If the thumbnail has not been downloaded, go ahead and download it
		if(!file_exists(DOWNLOAD_PATH . DIRECTORY_SEPARATOR . $this->video->getThumbnailFilename())){
			$this->downloadThumbnail();
		}
		return static::allDownloadedVideo($this->video);
	}

	abstract public function downloadThumbnail();

	abstract public function downloadVideo();

	public function applyArt(){
		$path = getcwd() . DIRECTORY_SEPARATOR . DOWNLOAD_PATH . DIRECTORY_SEPARATOR;
		$ffmpegAlbumArt = $path . $this->video->getThumbnailFilename();
		$ffmpegOutFile = $path . $this->video->getFilename() . $this->video->getFileExtension();
		$ffmpegTempFile = $path . $this->video->getFilename() . "-art.mp3";

		$result = static::runFFmpeg(["-i", static::ffmpegFile($ffmpegOutFile), "-i", static::ffmpegFile($ffmpegAlbumArt),
			"-y", "-c", "copy", "-map", "0", "-map", "1", "-id3v2_version", "3",
			"-metadata:s:v", "title=Album cover", "-metadata:s:v", "comment=Cover (Front)",
			static::ffmpegFile($ffmpegTempFile)]);
		if($result["exitCode"] === 0 && is_file($ffmpegTempFile)){
			rename($ffmpegTempFile, $ffmpegOutFile);
		}
		else{
			@unlink($ffmpegTempFile);
			error_log("Unable to apply album art to " . $ffmpegOutFile . ": " . $result["output"]);
		}

		$this->video->setDuration(SupportedSite::getDurationSeconds($ffmpegOutFile));

		return;
	}

	/**
	 * Converts mp4 video to mp3 audio using ffmpeg
	 *
	 * @throws \RuntimeException when the conversion fails
	 */
	public function convert(){
		$path = getcwd() . DIRECTORY_SEPARATOR . DOWNLOAD_PATH . DIRECTORY_SEPARATOR;
		$ffmpegInFile = $path . $this->video->getFilename() . ".mp4";
		$ffmpegOutFile = $path . $this->video->getFilename() . $this->video->getFileExtension();

		static::runFFmpegWithProgress(["-i", static::ffmpegFile($ffmpegInFile), "-y", "-q:a", "5", "-map", "a",
			static::ffmpegFile($ffmpegOutFile)], 1);

		return $ffmpegOutFile;
	}

	/**
	 * Runs ffmpeg and prints its progress to the UI as JSON objects until ffmpeg exits
	 *
	 * @param array $args ffmpeg arguments
	 * @param int $stage stage number reported to the UI
	 * @throws \RuntimeException when ffmpeg fails
	 */
	protected static function runFFmpegWithProgress(array $args, $stage){
		$logFile = tempnam(sys_get_temp_dir(), "audiodidact-ffmpeg-");
		$process = static::runFFmpeg($args, $logFile)["process"];

		$exitCode = -1;
		while(true){
			$status = proc_get_status($process);
			$progress = static::ffmpegProgress((string) @file_get_contents($logFile));
			if($progress !== null && $status["running"]){
				echo json_encode(['stage' => $stage, 'progress' => $progress]);
			}
			if(!$status["running"]){
				$exitCode = $status["exitcode"];
				break;
			}
			usleep(500000);
		}
		proc_close($process);
		$output = (string) @file_get_contents($logFile);
		@unlink($logFile);

		if($exitCode !== 0){
			error_log("ffmpeg failed with exit code " . $exitCode . ": " . $output);
			throw new \RuntimeException("Unable to convert the file");
		}
		echo json_encode(['stage' => $stage, 'progress' => 100]);
	}

	/**
	 * @param string $content ffmpeg output so far
	 * @return int|null percentage complete, or null if ffmpeg has not reported enough yet
	 */
	private static function ffmpegProgress($content){
		if(!preg_match("/Duration: (.*?), start:/", $content, $matches)){
			return null;
		}
		$duration = static::ffmpegTimeToSeconds($matches[1]);
		if(!preg_match_all("/time=(.*?) bitrate/", $content, $matches) || $duration <= 0){
			return 0;
		}
		$time = static::ffmpegTimeToSeconds(end($matches[1]));

		return intval(min(100, round(($time / $duration) * 100)));
	}

	/**
	 * @param string $time time in the form [[hh:]mm:]ss.xx
	 * @return float seconds
	 */
	private static function ffmpegTimeToSeconds($time){
		$ar = array_reverse(explode(":", (string) $time));
		$seconds = floatval($ar[0]);
		if(!empty($ar[1])){
			$seconds += intval($ar[1]) * 60;
		}
		if(!empty($ar[2])){
			$seconds += intval($ar[2]) * 60 * 60;
		}

		return $seconds;
	}

	/**
	 * Normalizes a URL found in a third-party page or API response so it can be fetched safely. Protocol-relative
	 * URLs ("//host/...") get "https:" added; the URL must then name http or https explicitly and its host must
	 * be one of the given domains. Fetch only the returned string: the original could be read as a local path.
	 *
	 * @param string $url
	 * @param string[] $domains
	 * @return string|null the URL to fetch, or null if it must not be fetched
	 */
	public static function remoteURL($url, array $domains){
		$url = trim((string) $url);
		if(mb_substr($url, 0, 2) === "//"){
			$url = "https:" . $url;
		}
		if(!preg_match('~^https?://~i', $url) || !static::urlHostMatches($url, $domains)){
			return null;
		}

		return $url;
	}

	/**
	 * Returns true if the URL's host is one of the given domains or a subdomain of one of them, and its scheme is
	 * http or https. A URL without a scheme is treated as https.
	 *
	 * @param string $url
	 * @param string[] $domains
	 * @return bool
	 */
	public static function urlHostMatches($url, array $domains){
		$url = trim((string) $url);
		if(mb_substr($url, 0, 2) === "//"){
			$url = "https:" . $url;
		}
		else if(!preg_match('~^[a-z][a-z0-9+.-]*://~i', $url)){
			$url = "https://" . $url;
		}
		$parts = parse_url($url);
		if(!is_array($parts) || empty($parts["host"]) || empty($parts["scheme"])){
			return false;
		}
		$scheme = mb_strtolower($parts["scheme"]);
		if($scheme !== "http" && $scheme !== "https"){
			return false;
		}
		$host = rtrim(mb_strtolower($parts["host"]), ".");
		foreach($domains as $domain){
			$domain = mb_strtolower($domain);
			if($host === $domain || mb_substr($host, -mb_strlen($domain) - 1) === "." . $domain){
				return true;
			}
		}

		return false;
	}

	/**
	 * Download the video to $localFile with a given $url
	 * While downloading output progress to UI as JSON array
	 *
	 * @param $url
	 * @param $localFile
	 * @return bool
	 * @throws \Exception
	 */
	protected function downloadWithPercentage($url, $localFile){
		$scheme = mb_strtolower((string) parse_url((string) $url, PHP_URL_SCHEME));
		if($scheme !== "http" && $scheme !== "https"){
			throw new \Exception("Download failed, the download URL was not http or https");
		}
		// Use CURL to get the download content length in order to print the progress
		$ch = curl_init($url);
		curl_setopt($ch, CURLOPT_NOBODY, true);
		curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
		curl_setopt($ch, CURLOPT_HEADER, true);
		curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
		curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
		$data = curl_exec($ch);
		if($data === false){
			throw new \Exception("Download failed, URL tried was " . $url . "\ncURL error (" . curl_errno($ch) . "): "
				. curl_error($ch));
		}
		curl_close($ch);

		// Get content length in bytes
		$contentLength = 'unknown';
		if(preg_match_all('/Content-Length: (\d+)/', $data, $matches)){
			$contentLength = (int)$matches[count($matches) - 1][count($matches[count($matches) - 1]) - 1];
		}

		if(intval($contentLength) > 0){
			// Open local and remote files for write and read respectively
			$remote = fopen($url, 'r');
			$local = fopen($localFile, 'w');

			$readBytes = 0;
			// Read until the end of the remote file
			while(!feof($remote)){
				// Read 4KB and write them to the local file
				$buffer = fread($remote, 4096);
				fwrite($local, $buffer);
				$readBytes += 4096;

				// Get progress percentage from the read bytes and total length
				$progress = min(100, 100 * $readBytes / $contentLength);
				// Print progress to the UI using a JSON array
				$response = ['stage' => 0, 'progress' => $progress];
				echo json_encode($response);
			}
			// Close the handles of both files
			fclose($remote);
			fclose($local);
		}
		else{
			error_log("Content length was 0 for URL: " . $url);
			throw new \Exception("Downloaded file length was 0, please try again later");
		}

		return true;
	}

	/**
	 * Returns the current Video object
	 *
	 * @return \AudioDidact\Video
	 */
	public function getVideo(){
		return $this->video;
	}

	public static function echoErrorJSON($message){
		echo json_encode(['stage' => -1, 'progress' => 0, 'error' => $message]);
	}
}
