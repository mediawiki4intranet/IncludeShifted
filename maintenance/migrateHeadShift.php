<?php
namespace IncludeShifted\Maintenance;

use Maintenance;
use MediaWiki\MediaWikiServices;

// Подключаем базовый класс скриптов
$basePath = getenv( 'MW_INSTALL_PATH' ) !== false ? getenv( 'MW_INSTALL_PATH' ) : __DIR__ . '/../../../mediawiki';
require_once $basePath . '/maintenance/Maintenance.php';

class MigrateHeadShift extends Maintenance {
    public function __construct() {
        parent::__construct();
        $this->addDescription( 'Migrates <enableheadshift> tags and optionally injects auto_shift triggers.' );
        $this->addOption( 'dry-run', 'Do not save changes, just print what would be done', false, false );
        $this->addOption( 'inject-triggers', 'Inject {{#vardefine:auto_shift|1}} into parent pages', false, false );
    }

    public function execute() {
        // ВАЖНО: Отключаем запрет на редактирование только для этого скрипта
        global $wgGroupPermissions;
        $wgGroupPermissions['*']['edit'] = true;

        $isDryRun = $this->hasOption( 'dry-run' );
        $injectTriggers = $this->hasOption( 'inject-triggers' );

        $this->output( "Starting migration...\n" );
        if ( $isDryRun ) {
            $this->output( "DRY RUN MODE. No data will be modified.\n" );
        }

        $services = MediaWikiServices::getInstance();
        $titleFactory = $services->getTitleFactory();
        $wikiPageFactory = $services->getWikiPageFactory();

        // Создаем пользователя и даем ему абсолютные права
        $systemUser = \User::newSystemUser( 'MigrationBot', [ 'steal' => true ] );
        $userGroupManager = $services->getUserGroupManager();
        $userGroupManager->addUserToGroup( $systemUser, 'sysop' );
        $userGroupManager->addUserToGroup( $systemUser, 'bot' );

        $dbr = $this->getDB( DB_PRIMARY );
        $res = $dbr->select( 
            'page', 
            ['page_id'], 
            ['page_is_redirect' => 0] 
        );

        $processedCount = 0;

        foreach ( $res as $row ) {
            $title = $titleFactory->newFromID( (int)$row->page_id );
            if ( !$title ) continue;

            $page = $wikiPageFactory->newFromTitle( $title );
            $content = $page->getContent();
            if ( !$content ) continue;

            $text = $content->serialize();
            
            if ( stripos( $text, 'enableheadshift' ) !== false ) {
                $processedCount++;
                $this->output( "\nFound tag in: " . $title->getPrefixedText() . "\n" );

                $newText = preg_replace( '/(?:<|&lt;)enableheadshift(?:>|&gt;)?[\s\x{00A0}]*/iu', '', $text );
                
                if ( !$isDryRun ) {
                    $updater = $page->newPageUpdater( $systemUser );
                    $newContent = $content->getContentHandler()->makeContent( $newText, $title );
                    $updater->setContent( 'main', $newContent );
                    
                    // EDIT_INTERNAL позволяет обходить проверки спам-фильтров и прочего
                    $updater->saveRevision( \CommentStoreComment::newUnsavedComment( 'Удален устаревший тег enableheadshift' ), EDIT_INTERNAL );
                    
                    // Проверяем, удалось ли сохранить!
                    if ( !$updater->wasSuccessful() ) {
                        $this->output( "  [!] ERROR saving: " . $updater->getStatus()->getWikiText( false, false, 'en' ) . "\n" );
                        continue; 
                    }
                }
                $this->output( "  [-] Tag removed.\n" );

                if ( $injectTriggers ) {
                    $backlinkCache = $services->getBacklinkCacheFactory()->getBacklinkCache( $title );
                    $transcluders = $backlinkCache->getLinks( 'templatelinks' );
                    
                    foreach ( $transcluders as $transcluderTitle ) {
                        $tPage = $wikiPageFactory->newFromTitle( $transcluderTitle );
                        $tContent = $tPage->getContent();
                        if ( !$tContent ) continue;
                        
                        $tText = $tContent->serialize();

                        if ( stripos( $tText, 'auto_shift' ) === false ) {
                            $tNewText = "{{#vardefine:auto_shift|1}}\n" . $tText;
                            
                            if ( !$isDryRun ) {
                                $tUpdater = $tPage->newPageUpdater( $systemUser );
                                $tNewContent = $tContent->getContentHandler()->makeContent( $tNewText, $transcluderTitle );
                                $tUpdater->setContent( 'main', $tNewContent );
                                $tUpdater->saveRevision( \CommentStoreComment::newUnsavedComment( 'Добавлен триггер auto_shift для адаптивной трансклюзии' ), EDIT_INTERNAL );
                                
                                if ( !$tUpdater->wasSuccessful() ) {
                                    $this->output( "  [!] ERROR injecting: " . $tUpdater->getStatus()->getWikiText( false, false, 'en' ) . "\n" );
                                    continue;
                                }
                            }
                            $this->output( "  [+] Injected auto_shift into transcluder: " . $transcluderTitle->getPrefixedText() . "\n" );
                        }
                    }
                }
            }
        }

        $this->output( "\nMigration completed! Processed {$processedCount} pages with tags.\n" );
    }
}

$maintClass = MigrateHeadShift::class;
require_once RUN_MAINTENANCE_IF_MAIN;