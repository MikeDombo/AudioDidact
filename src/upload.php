<?php

namespace AudioDidact;
require_once "header.php";
$outputDir = DOWNLOAD_PATH . DIRECTORY_SEPARATOR;

// Set some important constants/ini
ignore_user_abort(true);
ob_implicit_flush(true);

/*
 * Make sure user is logged in, set user variable to the session user.
 */
if(GlobalFunctions::userIsLoggedIn()){
	/** @var \AudioDidact\User $user */
	$user = $_SESSION["user"];
	if(!$user->isEmailVerified() && EMAIL_ENABLED){
		echo json_encode(['stage' => -1, 'error' => "Must verify email first!", 'progress' => 0]);
		exit(1);
	}
}
else{
	echo json_encode(['stage' => -1, 'error' => "Must be logged in to continue!", 'progress' => 0]);
	exit(1);
}
// Write session to file to prevent concurrency issues
session_write_close();
$dal = GlobalFunctions::getDAL();

// If a video is being requested, then add the video, otherwise just show the current feed
if(GlobalFunctions::fullVerifyCSRF() && isset($_FILES["yt"])){
	if($_FILES["yt"]["error"] > 0){
		echo json_encode(['error' => 'File Upload Error Code:' . intval($_FILES["yt"]["error"])]);
		exit(1);
	}
	$extension = mb_strtolower(pathinfo((string) $_FILES["yt"]["name"], PATHINFO_EXTENSION));
	if($extension !== "mp3" && $extension !== "mp4"){
		echo json_encode(['error' => 'Unsupported Extension!']);
		exit(1);
	}
	if(!is_uploaded_file($_FILES["yt"]["tmp_name"])){
		echo json_encode(['error' => 'File Upload Error']);
		exit(1);
	}

	// Check the album art before anything is written. Art may be a base64 data URI or an http(s) URL; the saved
	// file's extension always comes from the decoded image itself.
	try{
		$art = isset($_POST["art"]) ? trim((string) $_POST["art"]) : "";
		$artBytes = $art === "" ? AlbumArt::defaultArt() : AlbumArt::fromInput($art);
		AlbumArt::extensionFor($artBytes);
	}
	catch(\InvalidArgumentException $e){
		echo json_encode(['error' => $e->getMessage()]);
		exit(1);
	}

	// Name the file after its contents; the client's filename is never used as a path
	$generatedID = hash_file("sha256", $_FILES["yt"]["tmp_name"]);
	if(!move_uploaded_file($_FILES["yt"]["tmp_name"], $outputDir . $generatedID . "." . $extension)){
		echo json_encode(['error' => 'File Upload Error']);
		exit(1);
	}
	$thumbnailFilename = AlbumArt::save($artBytes, $generatedID, $outputDir);

	echo json_encode(['error' => false]);

	// Text is stored as entered and escaped when it is displayed
	$data = ["ID" => $generatedID, "description" => (string) ($_POST["description"] ?? ""),
		"title" => (string) ($_POST["title"] ?? ""), "author" => (string) ($_POST["author"] ?? ""),
		"filename" => (string) $_FILES["yt"]["name"],
		"thumbnailFilename" => $thumbnailFilename,
		"duration" => SupportedSites\SupportedSite::getDurationSeconds(DOWNLOAD_PATH . "/" . $generatedID . "." . $extension)];

	$isVideo = false;
	if(isset($_POST["audvid"])){
		$isVideo = boolval($_POST["audvid"]);
	}

	// Try to download all the files, but if an error occurs, do not add the video to the feed
	try{
		$download = new SupportedSites\ManualUpload($data, $isVideo);
		$video = $download->getVideo();

		// If not all thumbnail, video, and audio are downloaded, then download them in that order
		if(!$download->allDownloaded()){
			$download->downloadThumbnail();
			$download->downloadVideo();
			if(!$video->isIsVideo()){
				$download->convert();
			}
		}
		if(!$video->isIsVideo()){
			$download->applyArt();
		}
	}
	catch(\Exception $e){
		SupportedSites\SupportedSite::echoErrorJSON($e->getMessage());
		exit(1);
	}
	if(!$dal->inFeed($video, $user)){
		$dal->addVideo($video, $user);
	}
	PodTube::makeFullFeed($user, $dal);
}
