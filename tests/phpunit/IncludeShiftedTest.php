<?php
namespace IncludeShifted\Tests;

use MediaWikiIntegrationTestCase;
use ParserOptions;

/**
 * @covers \IncludeShifted\Hooks
 * @group IncludeShifted
 * @group Database
 */
class IncludeShiftedTest extends MediaWikiIntegrationTestCase {
    
    protected function setUp(): void {
        parent::setUp();
        
        // Базовая включаемая статья с заголовком 2-го уровня
        $this->editPage( 'TestArticleB', "== Заголовок в B ==\nТекст статьи" );
        
        // 1. Статья с локальным включением адаптивности
        $this->editPage( 'TestArticleLocal', "== Родитель ==\n{{:TestArticleB|shift_headings=1}}" );
        
        // 2. Статья с глобальным триггером vardefine
        $this->editPage( 'TestArticleGlobal', "{{#vardefine:auto_shift|1}}\n=== Родитель Глобальный ===\n{{:TestArticleB}}" );
    }

    public function testLocalParameterShiftsHeadings() {
        $services = $this->getServiceContainer();
        $title = $services->getTitleFactory()->newFromText( 'TestArticleLocal' );
        $page = $services->getWikiPageFactory()->newFromTitle( $title );
        
        $parserOptions = ParserOptions::newFromAnon();
        $html = $services->getContentRenderer()->getParserOutput( $page->getContent(), $title, null, $parserOptions )->getText();
        
        // При родителе == (h2), заголовок == (h2) должен стать <h3>
        $this->assertMatchesRegularExpression( '/<h3[^>]*>.*?Заголовок в B.*?<\/h3>/', $html, 'Локальный параметр должен активировать сдвиг' );
        $this->assertStringNotContainsString( 'shift_headings', $html, 'Технический параметр не должен просочиться в HTML' );
        $this->assertStringNotContainsString( 'mw-adaptive-wrapper', $html, 'Обертка должна быть удалена' );
    }

    public function testGlobalVariableShiftsHeadings() {
        $services = $this->getServiceContainer();
        $title = $services->getTitleFactory()->newFromText( 'TestArticleGlobal' );
        $page = $services->getWikiPageFactory()->newFromTitle( $title );
        
        $parserOptions = ParserOptions::newFromAnon();
        $html = $services->getContentRenderer()->getParserOutput( $page->getContent(), $title, null, $parserOptions )->getText();
        
        // При родителе === (h3), заголовок == (h2) должен сместиться на +2 и стать <h4>
        $this->assertMatchesRegularExpression( '/<h4[^>]*>.*?Заголовок в B.*?<\/h4>/', $html, 'Глобальная переменная должна активировать сдвиг адаптивно (+2 уровня)' );
    }
}