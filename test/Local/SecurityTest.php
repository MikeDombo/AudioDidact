<?php
require_once __DIR__ . "/../../src/header.php";
chdir(__DIR__ . "/../../src/");

use AudioDidact\AlbumArt;
use AudioDidact\GlobalFunctions;
use AudioDidact\SafeHttp;
use AudioDidact\SupportedSites\SoundCloud;
use AudioDidact\SupportedSites\SupportedSite;
use AudioDidact\SupportedSites\Vimeo;
use AudioDidact\SupportedSites\YouTube;
use AudioDidact\User;
use PHPUnit\Framework\TestCase;

/**
 * Regression tests for the security fixes: webID case, private feed access, description escaping, album art
 * handling, outbound URL checks, ffmpeg invocation and the download folder's .htaccess.
 *
 * @covers \AudioDidact\User
 * @covers \AudioDidact\GlobalFunctions
 * @covers \AudioDidact\AlbumArt
 * @covers \AudioDidact\SafeHttp
 * @covers \AudioDidact\SupportedSites\SupportedSite
 */
class SecurityTest extends TestCase {
	/** 1x1 transparent PNG */
	const PNG_BASE64 = "iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==";

	private static $tmpDir;

	public static function setUpBeforeClass(): void {
		self::$tmpDir = sys_get_temp_dir() . "/audiodidact-test-" . bin2hex(random_bytes(6)) . "/";
		mkdir(self::$tmpDir);
	}

	public static function tearDownAfterClass(): void {
		foreach(glob(self::$tmpDir . "{,.}*", GLOB_BRACE) as $f){
			if(is_file($f)){
				unlink($f);
			}
		}
		@rmdir(self::$tmpDir);
	}

	private static function makeUser($username, $email, $password){
		$u = new User();
		$u->setUsername($username);
		$u->setEmail($email);
		$u->setPasswd($password);
		$u->setWebID($username);

		return $u;
	}

	// ---- Lowercase webIDs ----

	public function testWebIDIsAlwaysLowercase(){
		$u = new User();
		$u->setWebID("MixedCase_User");
		$this->assertSame("mixedcase_user", $u->getWebID());
	}

	// ---- Private feed access is limited to the feed's owner ----

	public function testCredentialsMatchOnlyTheOwner(){
		$alice = self::makeUser("alice", "alice@example.com", "alice-password");
		$bob = self::makeUser("bob", "bob@example.com", "bob-password");

		$this->assertTrue($alice->credentialsMatch("alice", "alice-password"));
		$this->assertTrue($alice->credentialsMatch("ALICE", "alice-password"));
		$this->assertTrue($alice->credentialsMatch("alice@example.com", "alice-password"));
		$this->assertFalse($alice->credentialsMatch("alice", "wrong"));
		// Another account's valid credentials must not open this user's feed
		$this->assertTrue($bob->credentialsMatch("bob", "bob-password"));
		$this->assertFalse($alice->credentialsMatch("bob", "bob-password"));
		$this->assertFalse($alice->credentialsMatch("", "alice-password"));
	}

	// ---- Descriptions are escaped ----

	public function testDescriptionHTMLIsEscaped(){
		$html = GlobalFunctions::textToSafeHTML("<script>alert(1)</script><img src=x onerror=alert(2)>");
		$this->assertStringNotContainsString("<script", $html);
		$this->assertStringNotContainsString("<img", $html);
		$this->assertStringContainsString("&lt;script&gt;", $html);
	}

	public function testDescriptionLinksCannotBreakOutOfTheAttribute(){
		$html = GlobalFunctions::textToSafeHTML('see http://a.b/?"onmouseover="alert(document.domain)" now');
		$this->assertStringNotContainsString('"onmouseover', $html);
		$this->assertStringContainsString('<a href="http://a.b/" rel="noopener noreferrer nofollow" target="_blank">http://a.b/</a>?&quot;onmouseover', $html);

		$html = GlobalFunctions::textToSafeHTML("visit https://example.com/path?x=1&y=2.\nNext line");
		$this->assertStringContainsString('<a href="https://example.com/path?x=1&amp;y=2" rel="noopener noreferrer nofollow" target="_blank">https://example.com/path?x=1&amp;y=2</a>.', $html);
		$this->assertStringContainsString("<br />", $html);

		$this->assertStringNotContainsString("<a", GlobalFunctions::textToSafeHTML("javascript:alert(1)"));
	}

	public function testLegacyEntityEncodedDescriptionsDisplayOnce(){
		// Manual uploads used to be stored with htmlentities(..., ENT_HTML5)
		$stored = htmlentities('Tom & Jerry <b>', ENT_HTML5, "UTF-8");
		$this->assertSame("Tom &amp; Jerry &lt;b&gt;", GlobalFunctions::textToSafeHTML($stored));
	}

	// ---- Album art (C1) ----

	public function testAlbumArtExtensionComesFromImageBytes(){
		$png = base64_decode(self::PNG_BASE64);
		$this->assertSame("png", AlbumArt::extensionFor($png));

		// A MIME type naming PHP, or carrying shell syntax, is ignored: the file is saved as a .png
		foreach(['data:image/php;base64,', 'data:image/$(touch /tmp/audiodidact-pwned);base64,'] as $prefix){
			$bytes = AlbumArt::fromInput($prefix . self::PNG_BASE64);
			$name = AlbumArt::save($bytes, str_repeat("a", 64), self::$tmpDir);
			$this->assertSame(str_repeat("a", 64) . ".png", $name);
		}
		$this->assertFileDoesNotExist("/tmp/audiodidact-pwned");
		$this->assertEmpty(glob(self::$tmpDir . "*.php"));
	}

	public function testAlbumArtRejectsNonImages(){
		$this->expectException(\InvalidArgumentException::class);
		AlbumArt::extensionFor(AlbumArt::fromInput("data:image/png;base64," . base64_encode("GIF89a not really")));
	}

	public function testAlbumArtRejectsPHPPayload(){
		$bytes = AlbumArt::fromInput("data:image/php;base64," . base64_encode('<?php system($_GET["c"]);'));
		$this->expectException(\InvalidArgumentException::class);
		AlbumArt::save($bytes, str_repeat("b", 64), self::$tmpDir);
	}

	public function testAlbumArtRejectsUnsafeIDs(){
		$this->expectException(\InvalidArgumentException::class);
		AlbumArt::save(base64_decode(self::PNG_BASE64), "../evil", self::$tmpDir);
	}

	public function testDefaultAlbumArtIsAnImage(){
		$this->assertSame("png", AlbumArt::extensionFor(AlbumArt::defaultArt()));
	}

	// ---- Album art URLs (C2) ----

	public function urlsThatMustBeRejected(){
		return [
			["../config.yml"], ["/etc/passwd"], ["file:///etc/passwd"],
			["php://filter/convert.base64-encode/resource=index.php"], ["ftp://example.com/a.png"],
			["gopher://127.0.0.1:6379/_INFO"], ["http://127.0.0.1/"], ["http://localhost/"],
			["http://169.254.169.254/latest/meta-data/"], ["http://10.0.0.1/"], ["http://192.168.1.1/"],
			["http://[::1]/"], ["http://0.0.0.0/"], ["https:///nohost"], [""],
		];
	}

	/**
	 * @dataProvider urlsThatMustBeRejected
	 */
	public function testUnsafeArtURLsAreRejected($url){
		$this->assertFalse(SafeHttp::isAllowedURL($url));
		$this->expectException(\InvalidArgumentException::class);
		AlbumArt::fromInput($url === "" ? " " : $url);
	}

	public function testPublicHttpAndHttpsURLsAreAllowed(){
		// IP literals avoid depending on DNS during the test
		$this->assertTrue(SafeHttp::isAllowedURL("http://93.184.215.14/art.png"));
		$this->assertTrue(SafeHttp::isAllowedURL("https://93.184.215.14/art.jpg"));
	}

	public function testFetchRefusesPrivateAddresses(){
		$this->expectException(\RuntimeException::class);
		SafeHttp::fetch("http://127.0.0.1:1/", 1024);
	}

	// ---- Host checks use parse_url ----

	public function testSupportedSitesMatchTheRealHost(){
		$this->assertTrue(YouTube::supportsURL("https://www.youtube.com/watch?v=0cJqiO_Q0KA"));
		$this->assertTrue(YouTube::supportsURL("youtube.com/watch?v=0cJqiO_Q0KA"));
		$this->assertTrue(YouTube::supportsURL("https://m.youtube.com/watch?v=0cJqiO_Q0KA"));
		$this->assertTrue(YouTube::supportsURL("https://youtu.be/0cJqiO_Q0KA"));
		$this->assertFalse(YouTube::supportsURL("https://evil.example/?youtube.com"));
		$this->assertFalse(YouTube::supportsURL("https://youtube.com.evil.example/watch?v=0cJqiO_Q0KA"));
		$this->assertFalse(YouTube::supportsURL("https://notyoutube.com/watch?v=0cJqiO_Q0KA"));
		$this->assertFalse(YouTube::supportsURL("file:///youtube.com"));

		$this->assertTrue(Vimeo::supportsURL("https://vimeo.com/228614940"));
		$this->assertFalse(Vimeo::supportsURL("https://vimeo.com.evil.example/228614940"));

		$this->assertTrue(SoundCloud::supportsURL("https://soundcloud.com/user/track"));
		$this->assertFalse(SoundCloud::supportsURL("https://soundcloud.com.evil.example/user/track"));
		$this->assertFalse(SoundCloud::supportsURL("https://evil.example/soundcloud.com"));

		$this->assertTrue(SupportedSite::urlHostMatches("//i1.sndcdn.com/a.jpg", ["sndcdn.com"]));
	}

	public function testRemoteURLsAreFetchedOnlyOverHttp(){
		$this->assertSame("https://i1.sndcdn.com/a.jpg", SupportedSite::remoteURL("//i1.sndcdn.com/a.jpg", ["sndcdn.com"]));
		$this->assertSame("https://i.vimeocdn.com/x.jpg", SupportedSite::remoteURL("https://i.vimeocdn.com/x.jpg", ["vimeocdn.com"]));
		// A protocol-relative URL must become an https URL, never a local path
		$url = SupportedSite::remoteURL("//a-v2.sndcdn.com/../../etc/hostname", ["sndcdn.com"]);
		$this->assertStringStartsWith("https://", $url);
		$this->assertNull(SupportedSite::remoteURL("/etc/passwd", ["sndcdn.com"]));
		$this->assertNull(SupportedSite::remoteURL("i1.sndcdn.com/a.jpg", ["sndcdn.com"]));
		$this->assertNull(SupportedSite::remoteURL("file:///etc/passwd", ["sndcdn.com"]));
		$this->assertNull(SupportedSite::remoteURL("https://evil.example/a.jpg", ["sndcdn.com"]));
	}

	public function testSpecialIPv6AndMulticastRangesAreBlocked(){
		foreach(["::7f00:1", "::a9fe:a9fe", "::ffff:7f00:1", "::ffff:0:7f00:1", "::ffff:0:a9fe:a9fe", "64:ff9b::7f00:1", "64:ff9b::a9fe:a9fe", "64:ff9b:1::1", "2002:7f00:1::", "fec0::1", "ff02::1", "224.0.0.1",
			"239.255.255.250", "::ffff:127.0.0.1", "::ffff:169.254.169.254"] as $ip){
			$this->assertFalse(SafeHttp::isPublicIP($ip), $ip);
		}
		foreach(["8.8.8.8", "93.184.215.14", "2606:4700:4700::1111"] as $ip){
			$this->assertTrue(SafeHttp::isPublicIP($ip), $ip);
		}
	}

	public function testRoutingRemovesOnlyTheLeadingInstallFolder(){
		// A webID that contains the folder name must not be cut ("claudio" contains "audio")
		$this->assertSame([1 => "user", 2 => "claudio"], GlobalFunctions::requestPathSegments("/audio/user/claudio/", "audio/"));
		$this->assertSame([1 => "user", 2 => "claudio", 3 => "feed"], GlobalFunctions::requestPathSegments("/audio/user/claudio/feed/?x=1", "audio/"));
		$this->assertSame([1 => "user", 2 => "audio"], GlobalFunctions::requestPathSegments("/audio/user/audio/", "audio/"));
		$this->assertSame([], GlobalFunctions::requestPathSegments("/audio", "audio/"));
		$this->assertSame([], GlobalFunctions::requestPathSegments("/AUDIO/", "audio/"));
		$this->assertSame([1 => "faq"], GlobalFunctions::requestPathSegments("/audio/faq", "audio/"));
		// At the site root nothing is removed
		$this->assertSame([1 => "user", 2 => "claudio"], GlobalFunctions::requestPathSegments("/user/claudio/", ""));
		$this->assertSame([1 => "index.php"], GlobalFunctions::requestPathSegments("/index.php", ""));
		$this->assertSame([], GlobalFunctions::requestPathSegments("/", ""));
	}

	public function testRSSChannelDescriptionIsEscaped(){
		$u = new User();
		$u->setUsername("feedtest");
		$u->setWebID("feedtest");
		$details = $u->getFeedDetails();
		$details["description"] = '<script>alert(1)</script> http://a.b/?"onmouseover="x"';
		$u->setFeedDetails($details);
		$xml = \AudioDidact\PodTube::makeFullFeed($u, GlobalFunctions::getDAL(), true)->generateFeed();
		$this->assertStringNotContainsString("<script>", $xml);
		$this->assertStringNotContainsString('"onmouseover', $xml);
		$this->assertStringContainsString("&lt;script&gt;", $xml);
	}

	public function testBaseURLComesFromConfigNotTheHostHeader(){
		$php = escapeshellarg(PHP_BINARY);
		$script = escapeshellarg('require "' . addslashes(realpath(__DIR__ . "/../../src/header.php")) . '"; echo "\nRESULT=", LOCAL_URL, "|", SUBDIR, "\n";');
		// Load the app with a forged Host header and a configured base-url
		$out = (string) shell_exec("HTTP_HOST=evil.example AD_BASE_URL=https://Podcasts.Example.com:8443/audio " . $php . " -r " . $script . " 2>&1");
		$this->assertMatchesRegularExpression('~^RESULT=https://podcasts\.example\.com:8443/audio/\|audio/$~m', $out);
		$this->assertStringNotContainsString("evil.example", $out);
		// Without a base-url the app refuses to start
		$lines = [];
		exec("env -u AD_BASE_URL HTTP_HOST=evil.example " . $php . " -r " . $script . " 2>&1", $lines, $code);
		$this->assertSame(1, $code);
		$this->assertStringContainsString("set base-url", implode("\n", $lines));
		foreach(["ftp://example.com/", "example.com", "https:///x"] as $bad){
			$this->assertNull(parseBaseURL($bad), $bad);
		}
	}

	public function testSameHostCheck(){
		$this->assertTrue(GlobalFunctions::isSameHost("https://Example.com", "http://example.com/sub/"));
		$this->assertTrue(GlobalFunctions::isSameHost("http://example.com:8080/page", "http://example.com:8080/"));
		$this->assertFalse(GlobalFunctions::isSameHost("http://example.com:8081/page", "http://example.com:8080/"));
		$this->assertFalse(GlobalFunctions::isSameHost("https://evil.example", "https://example.com/"));
		$this->assertFalse(GlobalFunctions::isSameHost("https://example.com.evil.example", "https://example.com/"));
		$this->assertFalse(GlobalFunctions::isSameHost("null", "https://example.com/"));
	}

	// ---- ffmpeg runs without a shell ----

	public function testFFmpegArgumentsAreNotInterpretedByAShell(){
		if(trim((string) shell_exec("command -v ffmpeg")) === ""){
			$this->markTestSkipped("ffmpeg is not installed");
		}
		// A shell would create the marker file in the working directory
		$marker = getcwd() . "/audiodidact-pwned-marker";
		@unlink($marker);
		$file = self::$tmpDir . 'a$(touch audiodidact-pwned-marker);touch audiodidact-pwned-marker`touch audiodidact-pwned-marker` -i x.mp3';
		$result = SupportedSite::runFFmpeg(["-f", "lavfi", "-i", "sine=frequency=440:duration=2", "-q:a", "9",
			SupportedSite::ffmpegFile($file)]);
		$this->assertSame(0, $result["exitCode"], $result["output"]);
		$this->assertFileExists($file);

		$this->assertSame(2, SupportedSite::getDurationSeconds($file));
		$this->assertSame("00:00:02", SupportedSite::getDuration($file));
		$this->assertFileDoesNotExist($marker);

		$this->assertFalse(SupportedSite::getDurationSeconds(self::$tmpDir . "does-not-exist.mp3"));
	}

	// ---- Download folder ----

	public function testDownloadFolderHtaccessIsWrittenAndRepaired(){
		$dir = self::$tmpDir . "downloads";
		GlobalFunctions::ensureDownloadDirectory($dir);
		$htaccess = file_get_contents($dir . "/.htaccess");
		$this->assertStringContainsString("Options -Indexes", $htaccess);
		$this->assertStringContainsString("php_flag engine off", $htaccess);
		$this->assertStringContainsString("Require all denied", $htaccess);

		// An old or tampered .htaccess is replaced
		file_put_contents($dir . "/.htaccess", "Options +Indexes");
		GlobalFunctions::ensureDownloadDirectory($dir);
		$this->assertSame(GlobalFunctions::downloadDirectoryHtaccess(), file_get_contents($dir . "/.htaccess"));
		unlink($dir . "/.htaccess");
		rmdir($dir);
	}
}
