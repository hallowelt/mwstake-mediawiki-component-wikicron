<?php

namespace MWStake\MediaWiki\Component\WikiCron\Tests;

use MediaWiki\ObjectCache\ObjectCacheFactory;
use MediaWikiUnitTestCase;
use MWStake\MediaWiki\Component\ProcessManager\ManagedProcess;
use MWStake\MediaWiki\Component\WikiCron\ICronStore;
use MWStake\MediaWiki\Component\WikiCron\WikiCronManager;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\NullLogger;
use Wikimedia\ObjectCache\HashBagOStuff;
use Wikimedia\TestingAccessWrapper;

/**
 * @covers \MWStake\MediaWiki\Component\WikiCron\WikiCronManager
 */
class WikiCronManagerTest extends MediaWikiUnitTestCase {

	/** @var HashBagOStuff */
	private HashBagOStuff $cache;

	protected function setUp(): void {
		parent::setUp();
		$this->cache = new HashBagOStuff();
	}

	/**
	 * @covers \MWStake\MediaWiki\Component\WikiCron\WikiCronManager::syncRegistry
	 * @return void
	 */
	public function testSyncOnlyOnceWhileRegistryIsUnchanged() {
		$store = $this->getStoreMock();
		$store->expects( $this->exactly( 2 ) )->method( 'hasChanges' )->willReturn( null );
		$store->expects( $this->exactly( 2 ) )->method( 'insertCron' )->willReturn( true );

		$this->sync( $store, [ 'cron-a' => '0 1 * * *', 'cron-b' => '*/5 * * * *' ] );
		// Next request, same crons
		$this->sync( $store, [ 'cron-a' => '0 1 * * *', 'cron-b' => '*/5 * * * *' ] );
		// Order of registration does not matter
		$this->sync( $store, [ 'cron-b' => '*/5 * * * *', 'cron-a' => '0 1 * * *' ] );
	}

	/**
	 * @covers \MWStake\MediaWiki\Component\WikiCron\WikiCronManager::syncRegistry
	 * @return void
	 */
	public function testSyncAgainIfRegistryChanged() {
		$store = $this->getStoreMock();
		// 1 + 1 + 2 (all crons are synced if the registry changed)
		$store->expects( $this->exactly( 4 ) )->method( 'hasChanges' )->willReturn( false );
		$store->expects( $this->never() )->method( 'insertCron' );
		$store->expects( $this->never() )->method( 'updateCron' );

		$this->sync( $store, [ 'cron-a' => '0 1 * * *' ] );
		// Interval changed
		$this->sync( $store, [ 'cron-a' => '0 2 * * *' ] );
		// Cron added
		$this->sync( $store, [ 'cron-a' => '0 2 * * *', 'cron-b' => '0 3 * * *' ] );
		$this->sync( $store, [ 'cron-a' => '0 2 * * *', 'cron-b' => '0 3 * * *' ] );
	}

	/**
	 * @covers \MWStake\MediaWiki\Component\WikiCron\WikiCronManager::syncRegistry
	 * @return void
	 */
	public function testSyncPerWiki() {
		$store = $this->getStoreMock( [ 'wiki1', 'wiki2', 'wiki1' ] );
		$store->expects( $this->exactly( 2 ) )->method( 'hasChanges' )->willReturn( false );

		$this->sync( $store, [ 'cron-a' => '0 1 * * *' ] );
		$this->sync( $store, [ 'cron-a' => '0 1 * * *' ] );
		$this->sync( $store, [ 'cron-a' => '0 1 * * *' ] );
	}

	/**
	 * @covers \MWStake\MediaWiki\Component\WikiCron\WikiCronManager::syncRegistry
	 * @return void
	 */
	public function testNoSyncIfStoreIsNotReady() {
		$store = $this->createMock( ICronStore::class );
		$store->method( 'getWikiId' )->willReturn( 'wiki1' );
		$store->method( 'isReady' )->willReturnOnConsecutiveCalls( false, true );
		$store->expects( $this->once() )->method( 'hasChanges' )->willReturn( false );

		$this->sync( $store, [ 'cron-a' => '0 1 * * *' ] );
		// Must not have been marked as synced
		$this->sync( $store, [ 'cron-a' => '0 1 * * *' ] );
	}

	/**
	 * @param string[] $wikiIds
	 * @return ICronStore&MockObject
	 */
	private function getStoreMock( array $wikiIds = [ 'wiki1' ] ): ICronStore {
		$store = $this->createMock( ICronStore::class );
		$store->method( 'isReady' )->willReturn( true );
		if ( count( $wikiIds ) === 1 ) {
			$store->method( 'getWikiId' )->willReturn( $wikiIds[0] );
		} else {
			$store->method( 'getWikiId' )->willReturnOnConsecutiveCalls( ...$wikiIds );
		}
		return $store;
	}

	/**
	 * Simulates one request: new manager, crons registered, deferred sync
	 *
	 * @param ICronStore $store
	 * @param array $crons
	 * @return void
	 */
	private function sync( ICronStore $store, array $crons ) {
		$objectCacheFactory = $this->createMock( ObjectCacheFactory::class );
		$objectCacheFactory->method( 'getLocalServerInstance' )->willReturn( $this->cache );

		$manager = new WikiCronManager( $store, $objectCacheFactory, new NullLogger() );
		foreach ( $crons as $key => $interval ) {
			$manager->registerCron( $key, $interval, new ManagedProcess( [ 'step' => [ 'class' => 'Dummy' ] ] ) );
		}
		TestingAccessWrapper::newFromObject( $manager )->syncRegistry();
	}
}
