<?php
require_once __DIR__ . "/../../src/header.php";
chdir(__DIR__ . "/../../src/");

use AudioDidact\DB\MySQLDAL;
use AudioDidact\DB\SQLite;
use PHPUnit\Framework\TestCase;

/**
 * Existing mixed-case webIDs are lowercased by the database check.
 *
 * @covers \AudioDidact\DB\MySQLDAL
 * @covers \AudioDidact\DB\SQLite
 */
class WebIDMigrationTest extends TestCase {
	private static $mysql;

	public static function tearDownAfterClass(): void {
		if(self::$mysql !== null){
			self::$mysql->exec("DROP SCHEMA IF EXISTS phpunit_audiodidact_webid");
		}
	}

	public function dalProvider(){
		return [
			"sqlite" => [function(){
				return new SQLite(null, new \PDO("sqlite::memory:"));
			}],
			"mysql" => [function(){
				if(self::$mysql === null){
					$host = getenv("AD_MYSQL_TEST_HOST") ?: mb_split(";", PDO_STR)[0];
					self::$mysql = new \PDO($host, getenv("AD_MYSQL_TEST_USER") ?: DB_USER,
						getenv("AD_MYSQL_TEST_PASSWORD") !== false ? getenv("AD_MYSQL_TEST_PASSWORD") : DB_PASSWORD);
				}
				self::$mysql->exec("DROP SCHEMA IF EXISTS phpunit_audiodidact_webid; CREATE SCHEMA phpunit_audiodidact_webid; USE phpunit_audiodidact_webid");

				return new MySQLDAL(null, self::$mysql);
			}],
		];
	}

	/**
	 * @dataProvider dalProvider
	 */
	public function testMixedCaseWebIDsAreLowercased(callable $makeDAL){
		try{
			/** @var MySQLDAL $dal */
			$dal = $makeDAL();
		}
		catch(\PDOException $e){
			// In CI the database must be there; a skip would let a broken MySQL service pass unnoticed
			if(getenv("CI") !== false){
				throw $e;
			}
			$this->markTestSkipped("Database not available: " . $e->getMessage());
		}
		$dal->makeDB();
		$this->assertSame(0, $dal->verifyDB());

		$pdo = (new \ReflectionClass(\AudioDidact\DB\DAL::class))->getStaticPropertyValue("PDO");
		$insert = $pdo->prepare("INSERT INTO users (username, password, email, webID, feedText, feedLength, privateFeed, emailVerified)
			VALUES (:u, 'x', :e, :w, '', 25, 0, 0)");
		foreach([["alice", "Alice"], ["bob", "BoB"]] as $row){
			$insert->execute([":u" => $row[0], ":e" => $row[0] . "@example.com", ":w" => $row[1]]);
		}

		$this->assertSame(2, $dal->verifyDB());
		$dal->makeDB(2);
		$this->assertSame(0, $dal->verifyDB());

		$webIDs = $pdo->query("SELECT username, webID FROM users ORDER BY username")->fetchAll(\PDO::FETCH_KEY_PAIR);
		$this->assertSame(["alice" => "alice", "bob" => "bob"], $webIDs);

		// Lookups are case-insensitive from the caller's point of view
		$this->assertSame("bob", $dal->getUserByWebID("BOB")->getUsername());
		$this->assertSame("alice", $dal->getUserByWebID("Alice")->getUsername());
		$this->assertTrue($dal->webIDExists("ALICE"));
	}

	/**
	 * @dataProvider dalProvider
	 */
	public function testWebIDsStayUnique(callable $makeDAL){
		try{
			/** @var MySQLDAL $dal */
			$dal = $makeDAL();
		}
		catch(\PDOException $e){
			if(getenv("CI") !== false){
				throw $e;
			}
			$this->markTestSkipped("Database not available: " . $e->getMessage());
		}
		$dal->makeDB();
		$this->assertSame(0, $dal->verifyDB(), "a new database has the unique webID index");

		$alice = new \AudioDidact\User();
		$this->assertSame("Sign up success!", $alice->signup("alice", "alice-password", "alice@example.com", $dal, false));
		$alice = $dal->getUserByUsername("alice");
		$alice->setWebID("bob");
		$dal->updateUser($alice);

		// Bob's username would become the webID "bob", which Alice already uses
		$bob = new \AudioDidact\User();
		// The signup check must catch this, not the database index (which would fail with an "unknown error")
		$this->assertSame("Sign up failed:\nUsername or email already in use!",
			$bob->signup("Bob", "bob-password", "bob@example.com", $dal, false));
		$this->assertFalse($dal->usernameExists("bob"));

		// The database itself also refuses a duplicate webID
		$pdo = (new \ReflectionClass(\AudioDidact\DB\DAL::class))->getStaticPropertyValue("PDO");
		$this->expectException(\PDOException::class);
		$pdo->exec("INSERT INTO users (username, password, email, webID, feedText, feedLength, privateFeed, emailVerified)
			VALUES ('carol', 'x', 'carol@example.com', 'bob', '', 25, 0, 0)");
	}

	/**
	 * @dataProvider dalProvider
	 */
	public function testExistingDatabasesGetTheUniqueIndex(callable $makeDAL){
		try{
			/** @var MySQLDAL $dal */
			$dal = $makeDAL();
		}
		catch(\PDOException $e){
			if(getenv("CI") !== false){
				throw $e;
			}
			$this->markTestSkipped("Database not available: " . $e->getMessage());
		}
		$dal->makeDB();
		$pdo = (new \ReflectionClass(\AudioDidact\DB\DAL::class))->getStaticPropertyValue("PDO");
		// Simulate a database created before the index existed
		$pdo->exec($dal instanceof SQLite ? "DROP INDEX webID_unique" : "DROP INDEX webID_unique ON users");
		$this->assertSame(2, $dal->verifyDB());
		$dal->makeDB(2);
		$this->assertSame(0, $dal->verifyDB());
	}
}
