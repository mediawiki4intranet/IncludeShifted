<?php
namespace IncludeShifted;

use Config;
use MediaWiki\MediaWikiServices;
use MediaWiki\Content\TextContent;
use MediaWiki\Title\Title;
use Wikimedia\Parsoid\Core\TOCData;

class Hooks {
    private const ROOT_TITLE_KEY = 'IncludeShiftedRootTitle';

    public static function onParserAfterParse( $parser, &$text, $stripState ) {
        if ( is_object($stripState) ) {
            $text = $stripState->unstripBoth( $text );
        }

        $rootTitle = $parser->getTitle();
        if ( !$rootTitle instanceof Title ) {
            return true;
        }

        $parser->getOutput()->setExtensionData(
            self::ROOT_TITLE_KEY,
            self::normalizeTitleText( $rootTitle->getPrefixedText() )
        );

        return true;
    }

    public static function onParserOutputPostCacheTransform( $parserOutput, &$text, &$options ): void {
        $rootTitleText = $parserOutput->getExtensionData( self::ROOT_TITLE_KEY );
        if ( !is_string( $rootTitleText ) || $rootTitleText === '' ) {
            return;
        }

        $rootTitle = Title::newFromText( $rootTitleText );
        if ( !$rootTitle ) {
            return;
        }

        $services = MediaWikiServices::getInstance();
        $analysis = self::buildAnalysisGraph(
            $rootTitle,
            $services->getRevisionLookup(),
            $services->getMainConfig()
        );

        $rootAnalysis = $analysis[$rootTitle->getPrefixedText()] ?? null;
        if ( !$rootAnalysis || !$rootAnalysis['globalEnabled'] ) {
            return;
        }

        self::adjustTOCData( $parserOutput, $rootTitle->getPrefixedText(), $analysis );

        $headingPattern = '~<h([1-6])([^>]*)>(.*?)<mw:editsection page="(.*?)" section="(.*?)">(.*?)</mw:editsection>(.*?)</h\1>~is';
        $sourceStack = [ $rootTitle->getPrefixedText() ];
        $shiftStack = [ 0 ];
        $lastLevel = 1;

        $text = preg_replace_callback(
            $headingPattern,
            static function ( array $matches ) use (
                &$sourceStack,
                &$shiftStack,
                &$lastLevel,
                $rootTitle,
                $analysis
            ) {
                $fullMatch = $matches[0];
                $hLevel = (int)( $matches[1] ?? 0 );
                $hAttr = $matches[2] ?? '';
                $beforeEditSection = $matches[3] ?? '';
                $headingSource = self::normalizeTitleText( $matches[4] ?? $rootTitle->getPrefixedText() );
                $sectionId = $matches[5] ?? '';
                $editSectionContent = $matches[6] ?? '';
                $afterEditSection = $matches[7] ?? '';

                if ( !$hLevel ) {
                    return $fullMatch;
                }

                self::syncStacksForHeading(
                    $headingSource,
                    $analysis,
                    $sourceStack,
                    $shiftStack,
                    $lastLevel
                );

                $currentShift = (int)end( $shiftStack );
                $newLevel = min( 6, max( 1, $hLevel + $currentShift ) );
                $lastLevel = $newLevel;

                return "<h{$newLevel}{$hAttr}>{$beforeEditSection}"
                    . '<mw:editsection page="' . htmlspecialchars( $headingSource, ENT_QUOTES ) . '"'
                    . ' section="' . htmlspecialchars( $sectionId, ENT_QUOTES ) . '">'
                    . $editSectionContent
                    . '</mw:editsection>'
                    . $afterEditSection
                    . "</h{$newLevel}>";
            },
            $text
        );
    }

    private static function buildAnalysisGraph( Title $rootTitle, $revisionLookup, Config $config ): array {
        $cache = [];
        self::collectPageAnalysis( self::normalizeTitleText( $rootTitle->getPrefixedText() ), $revisionLookup, $config, $cache );
        return $cache;
    }

    private static function collectPageAnalysis( string $titleText, $revisionLookup, Config $config, array &$cache ): array {
        $titleText = self::normalizeTitleText( $titleText );
        if ( isset( $cache[$titleText] ) ) {
            return $cache[$titleText];
        }

        $title = Title::newFromText( $titleText );
        if ( !$title ) {
            return $cache[$titleText] = [
                'globalEnabled' => false,
                'links' => [],
                'minHeadingLevel' => null,
            ];
        }

        $text = self::getWikitextForTitle( $title, $revisionLookup );
        if ( $text === null ) {
            return $cache[$titleText] = [
                'globalEnabled' => false,
                'links' => [],
                'minHeadingLevel' => null,
            ];
        }

        $globalEnabled = (bool)$config->get( 'AutoHeadShift' ) || self::hasGlobalTrigger( $text );
        $links = self::extractMainNamespaceTransclusions( $text );
        $minHeadingLevel = self::extractMinHeadingLevel( $text );

        $cache[$titleText] = [
            'globalEnabled' => $globalEnabled,
            'links' => $links,
            'minHeadingLevel' => $minHeadingLevel,
        ];

        foreach ( array_keys( $links ) as $childTitleText ) {
            self::collectPageAnalysis( $childTitleText, $revisionLookup, $config, $cache );
        }

        return $cache[$titleText];
    }

    private static function getWikitextForTitle( Title $title, $revisionLookup ): ?string {
        $revRecord = $revisionLookup->getRevisionByTitle( $title );
        if ( !$revRecord ) {
            return null;
        }

        $content = $revRecord->getContent( 'main' );
        if ( !$content instanceof TextContent ) {
            return null;
        }

        return $content->getText();
    }

    private static function hasGlobalTrigger( string $text ): bool {
        return preg_match( '/__AUTOSHIFT__/iu', $text ) === 1
            || preg_match( '/\{\{\s*#vardefine\s*:\s*auto_shift\s*\|\s*1\s*}}/iu', $text ) === 1
            || preg_match( '/\{\{\s*#vardefine\s*:\s*auto_shift\s*\|\s*(true|yes)\s*}}/iu', $text ) === 1;
    }

    private static function extractMainNamespaceTransclusions( string $text ): array {
        $links = [];
        if ( preg_match_all( '/\{\{\s*:([^|}{\n]+)((?:\|[^{}]*)?)}}/u', $text, $matches, PREG_SET_ORDER ) ) {
            foreach ( $matches as $match ) {
                $rawTitle = trim( $match[1] );
                $title = Title::newFromText( $rawTitle );
                if ( !$title || $title->getNamespace() !== NS_MAIN ) {
                    continue;
                }

                $params = $match[2] ?? '';
                $links[self::normalizeTitleText( $title->getPrefixedText() )] = [
                    'shift' => preg_match( '/\|\s*shift_headings\s*=\s*1\b/i', $params ) === 1,
                ];
            }
        }

        return $links;
    }

    private static function syncStacksForHeading(
        string $headingSource,
        array $analysis,
        array &$sourceStack,
        array &$shiftStack,
        int $lastLevel
    ): void {
        $stackIndex = array_search( $headingSource, $sourceStack, true );
        if ( $stackIndex !== false ) {
            $sourceStack = array_slice( $sourceStack, 0, $stackIndex + 1 );
            $shiftStack = array_slice( $shiftStack, 0, $stackIndex + 1 );
            return;
        }

        for ( $i = count( $sourceStack ) - 1; $i >= 0; $i-- ) {
            $parentSource = $sourceStack[$i];
            $parentAnalysis = $analysis[$parentSource] ?? [ 'globalEnabled' => false, 'links' => [] ];
            $links = $parentAnalysis['links'] ?? [];
            if ( isset( $links[$headingSource] ) ) {
                $sourceStack = array_slice( $sourceStack, 0, $i + 1 );
                $shiftStack = array_slice( $shiftStack, 0, $i + 1 );

                $edgeShiftEnabled = $parentAnalysis['globalEnabled'] || !empty( $links[$headingSource]['shift'] );
                $childAnalysis = $analysis[$headingSource] ?? [ 'minHeadingLevel' => 2 ];
                $childMinHeadingLevel = $childAnalysis['minHeadingLevel'] ?? 2;
                $sourceStack[] = $headingSource;
                $shiftStack[] = $edgeShiftEnabled ? ( ( $lastLevel + 1 ) - $childMinHeadingLevel ) : 0;
                return;
            }
        }
    }

    private static function adjustTOCData( $parserOutput, string $rootTitleText, array $analysis ): void {
        $tocData = $parserOutput->getTOCData();
        if ( !$tocData instanceof TOCData ) {
            return;
        }

        $sourceStack = [ self::normalizeTitleText( $rootTitleText ) ];
        $shiftStack = [ 0 ];
        $lastLevel = 1;
        $oldLevel = 0;
        $newTocData = new TOCData();

        foreach ( $tocData->getSections() as $section ) {
            $source = self::normalizeTitleText( $section->fromTitle ?? $rootTitleText );
            self::syncStacksForHeading( $source, $analysis, $sourceStack, $shiftStack, $lastLevel );

            $currentShift = (int)end( $shiftStack );
            $newLevel = min( 6, max( 1, $section->hLevel + $currentShift ) );
            $lastLevel = $newLevel;

            $newSection = clone $section;
            $newTocData->processHeading( $oldLevel, $newLevel, $newSection );
            $newTocData->addSection( $newSection );
            $oldLevel = $newLevel;
        }

        $parserOutput->setTOCData( $newTocData );
    }

    private static function normalizeTitleText( string $titleText ): string {
        $decoded = htmlspecialchars_decode( $titleText, ENT_QUOTES );
        $decoded = rawurldecode( $decoded );
        $decoded = str_replace( '_', ' ', $decoded );

        $title = Title::newFromText( $decoded );
        if ( $title ) {
            return $title->getPrefixedText();
        }

        return trim( $decoded );
    }

    private static function extractMinHeadingLevel( string $text ): ?int {
        if ( !preg_match_all( '/^(={1,6})[^\n]*?\1[ \t]*$/m', $text, $matches ) ) {
            return null;
        }

        $levels = array_map( static fn ( string $eqs ): int => strlen( $eqs ), $matches[1] );
        return min( $levels );
    }
}
