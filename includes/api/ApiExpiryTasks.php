<?php

use BlueSpice\Api\Response\Standard;
use BlueSpice\Expiry\SpecialLogLogger;
use MediaWiki\Api\ApiMain;
use MediaWiki\Deferred\DeferredUpdates;
use MediaWiki\Title\Title;
use MediaWiki\User\UserIdentity;

class ApiExpiryTasks extends BSApiTasksBase {
	/** @var SpecialLogLogger */
	private $specialLogLogger;

	/**
	 * @param ApiMain $mainModule
	 * @param string $moduleName
	 * @param string $modulePrefix
	 */
	public function __construct( ApiMain $mainModule, $moduleName, $modulePrefix = '' ) {
		parent::__construct( $mainModule, $moduleName, $modulePrefix );
		$this->specialLogLogger = $this->services->getService( 'BSExpirySpecialLogLogger' );
	}

	/**
	 * @var string[]
	 */
	protected $aTasks = [ 'saveExpiry', 'changeDate', 'deleteExpiry', 'getDetailsForExpiry' ];

	/**
	 * @param \stdClass $oTaskData
	 * @param array $aParams
	 * @return Standard
	 */
	public function task_getDetailsForExpiry( $oTaskData, $aParams ) { // phpcs:ignore MediaWiki.NamingConventions.LowerCamelFunctionsName.FunctionName, Generic.Files.LineLength.TooLong
		$oResult = $this->makeStandardReturn();

		$iArticleId = isset( $oTaskData->articleId )
			? (int)$oTaskData->articleId
			: 0;

		$title = $iArticleId ? Title::newFromID( $iArticleId ) : null;
		if ( !$title || !$this->userCanOnTitle( $title, [] ) ) {
			$oResult->message = $oResult->errors[]
				= wfMessage( 'bs-expiry-unknown-page-msg' )->text();
			return $oResult;
		}

		$aExpiry = \BlueSpice\Expiry\Extension::getExpiryForPage( $iArticleId, false );

		if ( !$aExpiry ) {
			$oResult->message = $oResult->errors[]
				= wfMessage( 'bs-expiry-unknown-page-msg' )->text();
			return $oResult;
		}

		$aReturnData = [];
		$aReturnData['date'] = $aExpiry['exp_date'];
		$aReturnData['id'] = $aExpiry['exp_id'];
		$aReturnData['comment'] = $aExpiry['exp_comment'];

		$oResult->success = true;
		$oResult->payload = $aReturnData;
		return $oResult;
	}

	/**
	 * @param \stdClass $oTaskData
	 * @param array $aParams
	 * @return Standard
	 */
	public function task_changeDate( $oTaskData, $aParams ) { // phpcs:ignore MediaWiki.NamingConventions.LowerCamelFunctionsName.FunctionName, Generic.Files.LineLength.TooLong
		$oResult = $this->makeStandardReturn();

		$expiryIds = $oTaskData->ids ?? [];
		$expiryIds = array_map( static function ( $id ) {
			return (int)$id;
		}, $expiryIds );

		$date = DateTime::createFromFormat( "Y-m-d", $oTaskData->date );
		if ( !$date ) {
			$oResult->message = $oResult->errors[]
				= wfMessage( 'bs-expiry-error-invalid-date' )->text();
			return $oResult;
		}

		if ( empty( $expiryIds ) ) {
			$oResult->message = $oResult->errors[]
				= wfMessage( 'bs-expiry-unknown-page-msg' )->text();
			return $oResult;
		}

		$dbw = $this->services->getDBLoadBalancer()->getConnection( DB_PRIMARY );
		$rows = $dbw->select(
			[ 'p' => 'page', 'exp' => 'bs_expiry' ],
			[ 'exp.exp_id', 'p.page_id', 'p.page_title', 'p.page_namespace' ],
			[ 'exp.exp_id' => $expiryIds ],
			__METHOD__,
			[],
			[
				'p' => [
					'INNER JOIN', 'page_id = exp_page_id'
				]
			]
		);
		$titles = [];
		$allowedIds = [];
		foreach ( $rows as $row ) {
			$title = $this->services->getTitleFactory()->newFromRow( $row );
			if ( !$this->userCanOnTitle( $title, [ 'expirearticle' ] ) ) {
				$this->dieWithPermissionError();
			}
			$titles[] = $title;
			$allowedIds[] = (int)$row->exp_id;
		}
		if ( empty( $allowedIds ) ) {
			$oResult->message = $oResult->errors[]
				= wfMessage( 'bs-expiry-unknown-page-msg' )->text();
			return $oResult;
		}

		$res = $dbw->update(
			'bs_expiry',
			[ 'exp_date' => $date->format( 'Y-m-d' ) ],
			[ 'exp_id' => $allowedIds ],
			__METHOD__
		);

		foreach ( $titles as $title ) {
			$this->updateCache( $title, $this->getUser() );
			$this->specialLogLogger->log(
				$this->getUser(),
				$title,
				SpecialLogLogger::LOG_ACTION_CHANGE_DATE
			);
		}

		$oResult->success = $res;
		return $oResult;
	}

	/**
	 * @param \stdClass $oTaskData
	 * @param array $aParams
	 * @return Standard
	 * @throws MWException
	 */
	public function task_saveExpiry( $oTaskData, $aParams ) { // phpcs:ignore MediaWiki.NamingConventions.LowerCamelFunctionsName.FunctionName, Generic.Files.LineLength.TooLong
		$oResult = $this->makeStandardReturn();
		$oUser = $this->getUser();
		$bIsUpdate = false;
		if ( $oUser->isAnon() ) {
			$oResult->message = $oResult->errors[]
				= wfMessage( 'bs-permissionerror' )->text();
			return $oResult;
		}

		$sComment = strip_tags( empty( $oTaskData->comment ) ? '' : (string)$oTaskData->comment );

		$oTitle = null;
		if ( !empty( $oTaskData->pageName ) ) {
			$oTitle = Title::newFromText( $oTaskData->pageName );
		}
		if ( !empty( $oTaskData->page ) ) {
			$oTitle = Title::newFromText( $oTaskData->page );
		}

		$dbr = $this->services->getDBLoadBalancer()->getConnection( DB_REPLICA );
		// this is normally the case when clicking the expiry on a normal page
		// (not the overview specialpage) or the edit button on the specialpage
		// and data needs to be prefilled
		if ( !$oTitle && empty( $oTaskData->articleId ) && !empty( $oTaskData->id ) ) {
			$res = $dbr->select(
				'bs_expiry',
				'exp_page_id',
				[ 'exp_id' => (int)$oTaskData->id ],
				__METHOD__
			);
			if ( !$res ) {
				$oResult->message = $oResult->errors[] =
					wfMessage( 'bs-expiry-unknown-page-msg' )->text();
			}
			$row = $res->fetchRow();
			if ( empty( $row['exp_page_id'] ) ) {
				$oResult->message = $oResult->errors[] =
					wfMessage( 'bs-expiry-unknown-page-msg' )->text();
				return $oResult;
			}
			$oTaskData->articleId = (int)$row['exp_page_id'];
		}

		if ( !$oTitle && !empty( $oTaskData->articleId ) ) {
			$oTitle = Title::newFromID( $oTaskData->articleId );
		}

		if ( !$oTitle instanceof Title || !$oTitle->exists() ) {
			$oResult->message = $oResult->errors[] =
				wfMessage( 'bs-expiry-unknown-page-msg' )->text();
			return $oResult;
		}
		if ( !$this->userCanOnTitle( $oTitle, [ 'expirearticle' ] ) ) {
			$this->dieWithPermissionError();
		}

		$dateRaw = $oTaskData->date;
		if ( is_int( $dateRaw ) ) {
			$dateRaw = date( 'Y-m-d', $dateRaw );
		}
		$date = DateTime::createFromFormat( "Y-m-d", $dateRaw );
		if ( !$date ) {
			$oResult->message = $oResult->errors[]
				= wfMessage( 'bs-expiry-error-invalid-date' )->text();
			return $oResult;
		}

		$iExpiryId = property_exists( $oTaskData, 'id' ) ? (int)$oTaskData->id : 0;
		if ( $iExpiryId ) {
			$existingPageId = $this->retrieveArticleIdForExpiry( $iExpiryId );
			if ( $existingPageId === null ) {
				$oResult->message = $oResult->errors[] =
					wfMessage( 'bs-expiry-unknown-page-msg' )->text();
				return $oResult;
			}
			if ( $existingPageId !== (int)$oTitle->getArticleID() ) {
				$existingTitle = Title::newFromID( $existingPageId );
				if ( $existingTitle
					&& !$this->userCanOnTitle( $existingTitle, [ 'expirearticle' ] )
				) {
					$this->dieWithPermissionError();
				}
			}
		}
		if ( !$iExpiryId ) {
			$res = $dbr->select(
				'bs_expiry',
				'*',
				[
					'exp_page_id' => (int)$oTitle->getArticleID()
				],
				__METHOD__
			);
			if ( $res && $res->numRows() ) {
				$row = $res->fetchRow();
				$iExpiryId = (int)$row['exp_id'];
			}
		}
		if ( $iExpiryId > 0 ) {
			$bIsUpdate = true;
		}

		$aData = [
			'exp_page_id' => (int)$oTitle->getArticleID(),
			'exp_date' => $date->format( 'Y-m-d' ),
			'exp_comment' => $sComment
		];

		$dbw = $this->services->getDBLoadBalancer()->getConnection( DB_PRIMARY );
		if ( !$iExpiryId ) {
			$res = $dbw->insert( 'bs_expiry', $aData, __METHOD__ );
			if ( !$res ) {
				$oResult->message = $oResult->errors[] =
					wfMessage( 'bs-expiry-create-error' )->text();
				return $oResult;
			}

			$iExpiryId = $dbw->insertId();

			try {
				$this->services->getHookContainer()->run( 'BsExpiryOnSave', [
					$oTaskData,
					$iExpiryId,
					// deprecated
					$oTitle->getArticleID(),
					// deprecated
					$oUser->getId(),
					$oUser,
					$oTitle,
				] );
			} catch ( Exception $e ) {
				$oResult->message = $oResult->errors[] =
					$e->getMessage();
				return $oResult;
			}
		} else {
			$res = $dbw->update(
				'bs_expiry',
				$aData,
				[ 'exp_id' => $iExpiryId ],
				__METHOD__
			);
			if ( !$res ) {
				$oResult->message = $oResult->errors[] =
					wfMessage( 'bs-expiry-update-error' )->text();
				return $oResult;
			}

			try {
				$this->services->getHookContainer()->run( 'BsExpiryOnUpdate', [
					$oTaskData,
					$iExpiryId,
					$oUser,
					$oTitle,
				] );
			} catch ( Exception $e ) {
				$oResult->message = $oResult->errors[] =
					$e->getMessage();
				return $oResult;
			}
		}

		$oResult->success = true;

		$this->updateCache( $oTitle, $this->getUser() );

		if ( $bIsUpdate ) {
			$this->specialLogLogger->log(
				$this->getUser(),
				$oTitle,
				SpecialLogLogger::LOG_ACTION_CHANGE_DATE
			);
			$oResult->message = wfMessage( "bs-expiry-update-success" )->text();
		} else {
			$oResult->message = wfMessage( "bs-expiry-save-success" )->text();
		}

		return $oResult;
	}

	/**
	 * @param \stdClass $oTaskData
	 * @param array $aParams
	 * @return Standard
	 */
	public function task_deleteExpiry( $oTaskData, $aParams ) { // phpcs:ignore MediaWiki.NamingConventions.LowerCamelFunctionsName.FunctionName, Generic.Files.LineLength.TooLong
		$oResult = $this->makeStandardReturn();

		// Check if there is a expiryId
		$iExpiryId = (int)( $oTaskData->expiryId ?? 0 );
		if ( !$iExpiryId ) {
			$oResult->message = $oResult->errors[] =
				wfMessage( 'bs-expiry-unexpire-unsuccess' )->text();
			return $oResult;
		}
		// Never trust a page id from the request: use the page of the stored entry
		$iArticleId = $this->retrieveArticleIdForExpiry( $iExpiryId );
		if ( $iArticleId === null ) {
			$oResult->message = $oResult->errors[] =
				wfMessage( 'bs-expiry-unexpire-unsuccess' )->text();
			return $oResult;
		}
		$oTitle = $iArticleId ? Title::newFromID( $iArticleId ) : null;
		if ( $oTitle && !$this->userCanOnTitle( $oTitle, [ 'expiry-delete' ] ) ) {
			$this->dieWithPermissionError();
		}

		// All ok, do the actual deletion
		$dbw = $this->services->getDBLoadBalancer()->getConnection( DB_PRIMARY );
		$dbw->delete(
			'bs_expiry',
			[
				'exp_id' => $iExpiryId
			],
			__METHOD__
		);

		if ( $oTitle ) {
			$this->updateCache( $oTitle, $this->getUser() );
			$this->specialLogLogger->log(
				$this->getUser(),
				$oTitle,
				SpecialLogLogger::LOC_ACTION_DELETE
			);
		}

		$oResult->success = true;
		$oResult->message = wfMessage( 'bs-expiry-unexpire-success' )->text();
		return $oResult;
	}

	/**
	 * @return array
	 */
	protected function getRequiredTaskPermissions() {
		return [
			'getDetailsForExpiry' => [ 'read' ],
			'saveExpiry' => [ 'expirearticle' ],
			'changeDate' => [ 'expirearticle' ],
			'deleteExpiry' => [ 'expiry-delete' ]
		];
	}

	/**
	 * The task data uses ids that BSApiTasksBase cannot map to a title, so the
	 * per-page check of the base class does not run. Check here.
	 *
	 * @param Title $title
	 * @param string[] $rights in addition to 'read'
	 * @return bool
	 */
	private function userCanOnTitle( Title $title, array $rights ): bool {
		$pm = $this->services->getPermissionManager();
		foreach ( array_merge( [ 'read' ], $rights ) as $right ) {
			if ( !$pm->userCan( $right, $this->getUser(), $title ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * @param int $iExpiryId
	 * @return int|null
	 */
	private function retrieveArticleIdForExpiry( int $iExpiryId ) {
		$res = $this->getDB()->selectRow(
			'bs_expiry',
			[ 'exp_page_id' ],
			[ 'exp_id' => $iExpiryId ],
			__METHOD__
		);

		if ( !$res ) {
			return null;
		}
		return (int)$res->exp_page_id;
	}

	/**
	 * @param Title $title
	 * @param User $user
	 * @return void
	 */
	private function updateCache( Title $title, UserIdentity $user ) {
		$wikiPage = $this->services->getWikiPageFactory()->newFromTitle( $title );
		$wikiPage->doSecondaryDataUpdates( [
			'triggeringUser' => $user,
			'defer' => DeferredUpdates::POSTSEND
		] );
		$title->invalidateCache();
	}
}
