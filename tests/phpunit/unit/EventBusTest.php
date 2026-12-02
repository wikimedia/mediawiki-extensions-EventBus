<?php

use MediaWiki\Extension\EventBus\EventBus;
use MediaWiki\Extension\EventBus\EventFactory;
use MediaWiki\Json\FormatJson;
use Wikimedia\Http\MultiHttpClient;
use Wikimedia\Stats\StatsFactory;
use Wikimedia\Stats\UnitTestingHelper;

/**
 * @covers \MediaWiki\Extension\EventBus\EventBus
 * @group EventBus
 */
class EventBusTest extends MediaWikiUnitTestCase {

	public function testReplaceBinaryValues() {
		$stringVal = "hi there";
		$this->assertEquals( 'hi there', EventBus::replaceBinaryValues( $stringVal ) );

		$binaryVal = "\xFF\xFF\xFF\xFF";
		$expected = "data:application/octet-stream;base64," . base64_encode( $binaryVal );
		$this->assertEquals( $expected, EventBus::replaceBinaryValues( $binaryVal ) );
	}

	public function testReplaceBinaryValuesRecursive() {
		$binaryVal = "\xFF\xFF\xFF\xFF";

		$events = [
			[ "k1" => "v1", "o1" => [ "ok1" => $binaryVal ] ],
			[ "k1" => "v2", "o1" => [ "ok1" => "ov1" ] ]
		];

		$expected = [
			[ "k1" => "v1", "o1" => [
				"ok1" => "data:application/octet-stream;base64," . base64_encode( $binaryVal ) ]
			],
			[ "k1" => "v2", "o1" => [ "ok1" => "ov1" ] ]
		];

		EventBus::replaceBinaryValuesRecursive( $events );
		$this->assertEquals( $expected, $events );
	}

	public function testGetStreamNameFromEvent() {
		$event0 = [
			"meta" => [
				"stream" => "my_stream ",
				"id" => "0"
			]
		];
		$this->assertEquals(
			$event0["meta"]["stream"],
			EventBus::getStreamNameFromEvent( $event0 )
		);

		$event1 = [
			"meta" => [
				"id" => "1"
			]
		];

		$this->assertEquals(
			EventBus::VALUE_UNKNOWN,
			EventBus::getStreamNameFromEvent( $event1 )
		);
	}

	public function testGroupEventsByStream() {
		$events = [
			[
				"meta" => [
					"stream" => "my_stream ",
					"id" => "0"
				]
			],
			[
				"meta" => [
					"stream" => "my_stream ",
					"id" => "1"
				]
			],
			[
				"meta" => [
					"id" => "2"
				]
			],
		];
		$expected = [
			"my_stream" => [ $events[0], $events[1] ],
			EventBus::VALUE_UNKNOWN => [ $events[2] ]
		];

		$groupedEvents = EventBus::groupEventsByStream( $events );

		$this->assertEqualsCanonicalizing( $expected, $groupedEvents );
	}

	public static function provideAllowedTypes() {
		yield 'Nothing provided, defaults to TYPE_ALL' => [ '', EventBus::TYPE_ALL ];
		yield 'TYPE_ALL allows everything' => [ 'TYPE_ALL', EventBus::TYPE_ALL ];
		yield 'TYPE_NONE allows nothing' => [ 'TYPE_NONE', EventBus::TYPE_NONE ];
		yield 'TYPE_JOB allows only jobs' => [ 'TYPE_JOB', EventBus::TYPE_JOB ];
		yield 'Union types' => [ 'TYPE_EVENT|TYPE_PURGE', EventBus::TYPE_EVENT | EventBus::TYPE_PURGE ];
		yield 'Integer support' =>
		[ EventBus::TYPE_EVENT | EventBus::TYPE_PURGE, EventBus::TYPE_EVENT | EventBus::TYPE_PURGE ];
	}

	/**
	 * @dataProvider provideAllowedTypes
	 * @param string|int $enableEventBus
	 * @param int $expectedProducedTypes
	 */
	public function testAllowedTypes(
		$enableEventBus,
		int $expectedProducedTypes
	) {
		foreach ( [ EventBus::TYPE_EVENT, EventBus::TYPE_JOB, EventBus::TYPE_PURGE ] as $type ) {
			if ( $expectedProducedTypes & $type ) {
				$httpClient = $this->createNoOpMock( MultiHttpClient::class, [ 'runMulti' ] );
				$httpClient
					->expects( $this->once() )
					->method( 'runMulti' )
					->willReturn( [
						[
							'response' => [
								'code' => 201
							]
						]
					] );
			} else {
				$httpClient = $this->createNoOpMock( MultiHttpClient::class, [ 'runMulti' ] );
				$httpClient->expects( $this->never() )
					->method( 'runMulti' );
			}
			$eventBus = new EventBus(
				$httpClient,
				$enableEventBus,
				$this->createNoOpMock( EventFactory::class ),
				'test.org',
				1000000
			);
			$eventBus->send( '{"f1": "v1"}', $type );
		}
	}

	public static function provideBody() {
		yield 'Single event as string, under maxBatchByteSize' => [
			json_encode(
				[
					"schema" => "/mediawiki/job/1.0.0",
					"meta" => [
						"uri" => "https://placeholder.invalid/wiki/Special:Badtitle",
						"request_id" => "fc3a8587259ca5fc085ca830",
						"stream" => "my_stream"

					],
					"type" => "deletePage",
					"database" => "default",
					"params" => [
						"namespace" => 0,
						"title" => "test",
						"request_id" => "fc3a8587259ca5fc085ca830"
					]
				]
			),
			[
				[
					'response' => [
						'code' => 201
					]
				]
			],
			true
		];

		yield 'Single event as string, over maxBatchByteSize' => [
			json_encode(
				[
					"schema" => "/mediawiki/job/1.0.0",
					"meta" => [
						"uri" => "https://placeholder.invalid/wiki/Special:Badtitle",
						"request_id" => "fc3a8587259ca5fc085ca830",
						"stream" => "my_stream"

					],
					"type" => "deletePage",
					"database" => "default",
					"params" => [
						"namespace" => 0,
						"title" => "test",
						"request_id" => "fc3a8587259ca5fc085ca830",
						"large_string" => str_repeat( "a", 1000 )
					]
				]
			),
			[
				[
					'response' => [
						'code' => 201
					]
				]
			],
			true
		];

		yield "Multiple events as string that require partition" => [
			json_encode(
				[
					[
						"schema" => "/mediawiki/job/1.0.0",
						"meta" => [
							"uri" => "https://placeholder.invalid/wiki/Special:Badtitle",
							"request_id" => "fc3a8587259ca5fc085ca830",
							"stream" => "my_stream"
						],
						"type" => "deletePage",
						"database" => "default",
						"params" => [
							"namespace" => 0,
							"title" => "test",
							"request_id" => "fc3a8587259ca5fc085ca830"
						]
					],
					[
						"schema" => "/mediawiki/job/2.0.0",
						"meta" => [
							"uri" => "https://placeholder.invalid/wiki/Special:Badtitle",
							"request_id" => "2fc3a8587259ca5fc085ca830",
							"stream" => "my_stream"
						],
						"type" => "deletePage",
						"database" => "default",
						"params" => [
							"namespace" => 0,
							"title" => "test2",
							"request_id" => "2fc3a8587259ca5fc085ca830"
						]
					],
					[
						"schema" => "/mediawiki/job/3.0.0",
						"meta" => [
							"uri" => "https://placeholder.invalid/wiki/Special:Badtitle",
							"request_id" => "3fc3a8587259ca5fc085ca830",
							"stream" => "my_stream"
						],
						"type" => "deletePage",
						"database" => "default",
						"params" => [
							"namespace" => 0,
							"title" => "test3",
							"request_id" => "3fc3a8587259ca5fc085ca830"
						]
					],
				]
			),
			[
				[
					'response' => [
						'code' => 201
					]
				],
				[
					'response' => [
						'code' => 201
					]
				],
				[
					'response' => [
						'code' => 201
					]
				]
			],
			true
		];

		yield 'Single event, 400 response' => [
			[
				[
					"schema" => "/mediawiki/job/111.0.0",
					"meta" => [
						"uri" => "https://placeholder.invalid/wiki/Special:Badtitle",
						"request_id" => "fc3a8587259ca5fc085ca830",
						"stream" => "my_stream"
					],
					"type" => "deletePage",
					"database" => "default",
					"params" => [
						"namespace" => 0,
						"title" => "test",
						"request_id" => "fc3a8587259ca5fc085ca830"
					]
				]
			],
			[
				[
					'response' => [
						'code' => 400,
						'reason' => 'Incorrect schema'
					]
				]
			],
			[ "Unable to deliver all events: 400: Incorrect schema" ]
		];
	}

	/**
	 * @dataProvider provideBody
	 * @param string|array $body
	 * @param array $httpResponse
	 * @param bool|string $expectedResponse
	 * @throws Exception
	 */
	public function testSend(
		$body,
		$httpResponse,
		$expectedResponse
	) {
		$httpClient = $this->createNoOpMock( MultiHttpClient::class, [ 'runMulti' ] );
		$httpClient
			->expects( $this->once() )
			->method( 'runMulti' )
			->willReturnCallback( function ( $reqs ) use ( $httpResponse ) {
				foreach ( $reqs as $req ) {
					$this->assertIsString( $req['body'] );
				}
				return $httpResponse;
			} );

		$eventBus = new EventBus(
			$httpClient,
			EventBus::TYPE_ALL,
			$this->createNoOpMock( EventFactory::class ),
			'test.org',
			300,
			null,
			false,
			"test_eventbus",
			null
		);
		$this->assertSame( $expectedResponse, $eventBus->send( $body, EventBus::TYPE_ALL ) );
	}

	/**
	 * @param string $streamName
	 * @param string $id
	 * @return array
	 */
	private static function newTestEvent( string $streamName, string $id ): array {
		return [
			"schema" => "/mediawiki/job/1.0.0",
			"meta" => [
				"stream" => $streamName,
				"id" => $id,
			],
			"type" => "deletePage",
		];
	}

	/**
	 * @param array $httpResponses the responses that runMulti returns
	 * @return MultiHttpClient
	 */
	private function newHttpClientWithResponses( array $httpResponses ): MultiHttpClient {
		$httpClient = $this->createNoOpMock( MultiHttpClient::class, [ 'runMulti' ] );
		$httpClient->method( 'runMulti' )->willReturn( $httpResponses );
		return $httpClient;
	}

	/**
	 * @param MultiHttpClient $httpClient
	 * @param UnitTestingHelper $stats
	 * @param int $maxBatchByteSize
	 * @return EventBus
	 */
	private function newEventBusWithStats(
		MultiHttpClient $httpClient,
		UnitTestingHelper $stats,
		int $maxBatchByteSize = 1000000
	): EventBus {
		return new EventBus(
			$httpClient,
			EventBus::TYPE_ALL,
			$this->createNoOpMock( EventFactory::class ),
			'test.org',
			$maxBatchByteSize,
			null,
			false,
			"test_eventbus",
			$stats->getStatsFactory()
		);
	}

	public function testSendCountsAllEventsAsAcceptedOnSuccess() {
		$stats = StatsFactory::newUnitTestingHelper()->withComponent( 'EventBus' );
		$eventBus = $this->newEventBusWithStats(
			$this->newHttpClientWithResponses( [ [ 'response' => [ 'code' => 201 ] ] ] ),
			$stats
		);

		$result = $eventBus->send( [
			self::newTestEvent( 'stream_a', '1' ),
			self::newTestEvent( 'stream_b', '2' ),
		], EventBus::TYPE_JOB );

		$this->assertTrue( $result );
		$this->assertSame( 2.0, $stats->sum( 'events_outgoing_total' ) );
		$this->assertSame( 2.0, $stats->sum( 'events_accepted_total' ) );
		$this->assertSame(
			[],
			preg_grep( '/events_failed/', $stats->getAllFormatted() ),
			'A successful request must not record failed events'
		);
	}

	public static function provideFailedRequestWithoutFailedEventsInBody() {
		yield 'Timeout or connection failure (code 0)' => [
			[ 'code' => 0, 'reason' => '', 'body' => '', 'error' => 'Connection timed out' ],
			'0',
			"Unable to deliver all events: Connection timed out",
		];
		yield 'Error page from a proxy (503 with HTML body)' => [
			[
				'code' => 503,
				'reason' => 'Service Unavailable',
				'body' => '<html><body>upstream connect error</body></html>',
			],
			'503',
			"Unable to deliver all events: 503: Service Unavailable",
		];
		yield 'Server error with no body (500)' => [
			[ 'code' => 500, 'reason' => 'Internal Server Error' ],
			'500',
			"Unable to deliver all events: 500: Internal Server Error",
		];
	}

	/**
	 * @dataProvider provideFailedRequestWithoutFailedEventsInBody
	 */
	public function testSendCountsAllEventsAsFailedWhenResponseDoesNotIdentifyThem(
		array $httpResponse,
		string $expectedStatusCode,
		string $expectedResult
	) {
		$stats = StatsFactory::newUnitTestingHelper()->withComponent( 'EventBus' );
		$eventBus = $this->newEventBusWithStats(
			$this->newHttpClientWithResponses( [ [ 'response' => $httpResponse ] ] ),
			$stats
		);

		$result = $eventBus->send( [
			self::newTestEvent( 'test_stream', '1' ),
			self::newTestEvent( 'test_stream', '2' ),
		], EventBus::TYPE_JOB );

		$this->assertSame( [ $expectedResult ], $result );
		$this->assertSame( 2.0, $stats->sum( 'events_outgoing_by_stream_total{stream_name="test_stream"}' ) );
		$this->assertSame( 2.0, $stats->sum(
			'events_failed_total{failure_kind="unspecified",status_code="' . $expectedStatusCode . '"}'
		) );
		$this->assertSame( 2.0, $stats->sum(
			'events_failed_by_stream_total{failure_kind="unspecified",' .
				'status_code="' . $expectedStatusCode . '",stream_name="test_stream"}'
		) );
		$this->assertSame( 0.0, $stats->sum( 'events_accepted_total' ) );
	}

	public static function provideFailedEventsInBody() {
		yield 'Partial success (207) lists the failed events' => [
			207,
			'invalid',
			[ 'invalid' => [ [ 'event' => self::newTestEvent( 'test_stream', '1' ) ] ] ],
			1.0,
		];
		yield 'Server error (500) lists the failed events' => [
			500,
			'error',
			[
				'error' => [
					[ 'event' => self::newTestEvent( 'test_stream', '1' ) ],
					[ 'event' => self::newTestEvent( 'test_stream', '2' ) ],
				],
			],
			2.0,
		];
	}

	/**
	 * @dataProvider provideFailedEventsInBody
	 */
	public function testSendCountsFailedEventsFromResponseBody(
		int $code,
		string $failureKind,
		array $responseBody,
		float $expectedFailedCount
	) {
		$stats = StatsFactory::newUnitTestingHelper()->withComponent( 'EventBus' );
		$eventBus = $this->newEventBusWithStats(
			$this->newHttpClientWithResponses( [
				[ 'response' => [ 'code' => $code, 'reason' => 'x', 'body' => json_encode( $responseBody ) ] ],
			] ),
			$stats
		);

		$eventBus->send( [
			self::newTestEvent( 'test_stream', '1' ),
			self::newTestEvent( 'test_stream', '2' ),
		], EventBus::TYPE_JOB );

		$this->assertSame( $expectedFailedCount, $stats->sum( 'events_failed_total' ) );
		$this->assertSame(
			$expectedFailedCount,
			$stats->sum(
				'events_failed_by_stream_total{failure_kind="' . $failureKind . '",stream_name="test_stream"}'
			)
		);
		$this->assertSame( 2.0 - $expectedFailedCount, $stats->sum( 'events_accepted_total' ) );
	}

	public function testSendCountsOnlyEventsOfFailedPartition() {
		$stats = StatsFactory::newUnitTestingHelper()->withComponent( 'EventBus' );
		$events = [
			self::newTestEvent( 'stream_a', '1' ),
			self::newTestEvent( 'stream_b', '2' ),
		];
		// Make the batch too large for one request, so that each event goes in its own request.
		$maxBatchByteSize = strlen( FormatJson::encode( [ $events[0] ], false, FormatJson::ALL_OK ) ) + 1;
		$eventBus = $this->newEventBusWithStats(
			$this->newHttpClientWithResponses( [
				[ 'response' => [ 'code' => 0, 'reason' => '', 'body' => '', 'error' => 'Connection timed out' ] ],
				[ 'response' => [ 'code' => 201 ] ],
			] ),
			$stats,
			$maxBatchByteSize
		);

		$eventBus->send( $events, EventBus::TYPE_JOB );

		$this->assertSame( 1.0, $stats->sum( 'event_batch_partitioned_total' ) );
		$this->assertSame( 1.0, $stats->sum( 'events_failed_total' ) );
		$this->assertSame( 1.0, $stats->sum( 'events_failed_by_stream_total{stream_name="stream_a"}' ) );
		$this->assertSame( 1.0, $stats->sum( 'events_accepted_total' ) );
	}

	public function testSendCountsUnserializableEventsAsFailed() {
		$stats = StatsFactory::newUnitTestingHelper()->withComponent( 'EventBus' );
		$httpClient = $this->createNoOpMock( MultiHttpClient::class, [ 'runMulti' ] );
		$httpClient->expects( $this->never() )->method( 'runMulti' );
		$eventBus = $this->newEventBusWithStats( $httpClient, $stats );
		$unserializableEvent = self::newTestEvent( 'test_stream', '1' );
		// JSON cannot encode INF.
		$unserializableEvent['value'] = INF;

		$result = $eventBus->send( [ $unserializableEvent ], EventBus::TYPE_JOB );

		$this->assertSame( "Unable to serialize events", $result );
		$this->assertSame( 1.0, $stats->sum( 'event_batch_not_serializable_total' ) );
		$this->assertSame( 1.0, $stats->sum(
			'events_failed_by_stream_total{failure_kind="events_unserializable",' .
				'status_code="none",stream_name="test_stream"}'
		) );
	}
}
