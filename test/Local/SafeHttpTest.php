<?php
require_once __DIR__ . "/../../src/header.php";
chdir(__DIR__ . "/../../src/");

use AudioDidact\SafeHttp;
use PHPUnit\Framework\TestCase;

/**
 * SafeHttp treats 127.0.0.1 as public here, and every other address the usual way, so a local test server can
 * stand in for a public host while redirects to any other address are still refused.
 */
class LoopbackAllowedSafeHttp extends SafeHttp {
	public static function isPublicIP($ip){
		return $ip === "127.0.0.1" || parent::isPublicIP($ip);
	}
}

/**
 * Treats the whole 127.0.0.0/8 range as public, to prove the "private" redirect target below is reachable
 */
class AnyLoopbackAllowedSafeHttp extends SafeHttp {
	public static function isPublicIP($ip){
		return mb_strpos($ip, "127.") === 0 || parent::isPublicIP($ip);
	}
}

/**
 * @covers \AudioDidact\SafeHttp
 */
class SafeHttpTest extends TestCase {
	private static $server;
	private static $port;
	private static $dir;

	public static function setUpBeforeClass(): void {
		self::$dir = sys_get_temp_dir() . "/audiodidact-safehttp-" . bin2hex(random_bytes(4));
		mkdir(self::$dir);
		file_put_contents(self::$dir . "/router.php", <<<'PHP'
<?php
$port = $_SERVER["SERVER_PORT"];
switch(parse_url($_SERVER["REQUEST_URI"], PHP_URL_PATH)){
	case "/image": echo "image-bytes"; break;
	case "/big": echo str_repeat("x", 5000); break;
	case "/redirect-same": header("Location: /image", true, 302); break;
	case "/redirect-private": header("Location: http://127.0.0.2:$port/image", true, 302); break;
	case "/redirect-file": header("Location: file:///etc/passwd", true, 302); break;
	case "/loop": header("Location: /loop", true, 302); break;
	default: http_response_code(404);
}
PHP
		);
		for($attempt = 0; $attempt < 5 && self::$server === null; $attempt++){
			$port = random_int(20000, 40000);
			// Listen on every address, so a redirect to 127.0.0.2 reaches a real server
			$process = proc_open([PHP_BINARY, "-S", "0.0.0.0:" . $port, self::$dir . "/router.php"],
				[0 => ["pipe", "r"], 1 => ["file", "/dev/null", "w"], 2 => ["file", "/dev/null", "w"]], $pipes);
			for($i = 0; $i < 50; $i++){
				$socket = @fsockopen("127.0.0.1", $port, $errno, $errstr, 0.1);
				if($socket){
					fclose($socket);
					self::$server = $process;
					self::$port = $port;
					break;
				}
				usleep(100000);
			}
			if(self::$server === null){
				proc_terminate($process);
			}
		}
		if(self::$server === null){
			throw new \RuntimeException("Could not start the local test server");
		}
	}

	public static function tearDownAfterClass(): void {
		if(self::$server !== null){
			proc_terminate(self::$server);
		}
		@unlink(self::$dir . "/router.php");
		@rmdir(self::$dir);
	}

	private function url($path){
		return "http://127.0.0.1:" . self::$port . $path;
	}

	public function testFetchesFromAnAllowedHost(){
		$this->assertSame("image-bytes", LoopbackAllowedSafeHttp::fetch($this->url("/image"), 1024));
	}

	public function testFollowsRedirectsToAllowedHosts(){
		$this->assertSame("image-bytes", LoopbackAllowedSafeHttp::fetch($this->url("/redirect-same"), 1024));
	}

	public function testTheRedirectTargetIsReachable(){
		// Without this, the re-check test below could pass only because nothing answers at 127.0.0.2
		$this->assertSame("image-bytes", AnyLoopbackAllowedSafeHttp::fetch($this->url("/redirect-private"), 1024));
	}

	public function testRechecksEveryRedirect(){
		$this->expectException(\RuntimeException::class);
		$this->expectExceptionMessage("Only public http and https URLs can be used.");
		LoopbackAllowedSafeHttp::fetch($this->url("/redirect-private"), 1024);
	}

	public function testRefusesRedirectsToOtherSchemes(){
		$this->expectException(\RuntimeException::class);
		$this->expectExceptionMessage("Only public http and https URLs can be used.");
		LoopbackAllowedSafeHttp::fetch($this->url("/redirect-file"), 1024);
	}

	public function testStopsRedirectLoops(){
		$this->expectException(\RuntimeException::class);
		$this->expectExceptionMessage("That URL redirected too many times.");
		LoopbackAllowedSafeHttp::fetch($this->url("/loop"), 1024);
	}

	public function testEnforcesTheSizeLimit(){
		$this->expectException(\RuntimeException::class);
		$this->expectExceptionMessage("The file at that URL is too large.");
		LoopbackAllowedSafeHttp::fetch($this->url("/big"), 1000);
	}

	public function testTheRealPolicyRefusesTheLocalServer(){
		$this->expectException(\RuntimeException::class);
		$this->expectExceptionMessage("Only public http and https URLs can be used.");
		SafeHttp::fetch($this->url("/image"), 1024);
	}
}
