<?php

namespace Payplug\PayplugWoocommerce\Tests\phpunit\src\Model;

use Payplug\PayplugWoocommerce\Model\Lock;
use PHPUnit\Framework\TestCase;

class Lock_test extends TestCase
{
    /** @var string database of another shop on the same MySQL server, created by this test only */
    private $other_database;

    /** @var string */
    private $table;

    protected function setUp(): void
    {
        global $wpdb;

        parent::setUp();
        $this->table = $wpdb->base_prefix . 'woocommerce_payplug_lock';
        $this->other_database = 'payplug_lock_test_' . bin2hex(random_bytes(6));

        $errors = $wpdb->suppress_errors();
        $created = $wpdb->query("CREATE DATABASE `{$this->other_database}`");
        $wpdb->suppress_errors($errors);

        if (!$created) {
            $this->other_database = '';
            self::markTestSkipped('The MySQL user of the tests cannot create a second database.');
        }

        self::assertTrue($wpdb->query("CREATE TABLE `{$this->other_database}`.`{$this->table}` (`id` INT NOT NULL AUTO_INCREMENT, `payment_id` VARCHAR(50) NOT NULL, PRIMARY KEY (`id`))"));
        Lock::delete_lock_table();
    }

    protected function tearDown(): void
    {
        global $wpdb;

        if ('' !== $this->other_database) {
            $wpdb->query("DROP DATABASE `{$this->other_database}`");
            Lock::delete_lock_table();
            Lock::create_lock_table();
        }
        parent::tearDown();
    }

    public function testTheTableOfAnotherDatabaseDoesNotHideAMissingIdColumn(): void
    {
        Lock::create_lock_table();

        $this->assert_the_lock_works('pay_1');
    }

    public function testATableAlreadyMissingItsIdColumnIsRepaired(): void
    {
        global $wpdb;
        $wpdb->query("CREATE TABLE `{$this->table}` (`payment_id` VARCHAR(50) NOT NULL, `created` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP, PRIMARY KEY (`payment_id`))");
        $wpdb->insert($this->table, ['payment_id' => 'pay_old']);

        Lock::create_lock_table();
        Lock::create_lock_table();

        $this->assert_the_lock_works('pay_1');
    }

    private function assert_the_lock_works(string $payment_id): void
    {
        $id = Lock::insert_lock($payment_id);

        self::assertGreaterThan(0, $id);
        self::assertFalse(Lock::locked($payment_id, $id));
        self::assertEquals($id, Lock::get_lock_by_payment_id($payment_id)->id);
    }
}
