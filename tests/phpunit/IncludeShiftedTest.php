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
        
        // --- 3. ТРЕХУРОВНЕВЫЙ КЕЙС ---
        $this->editPage( 'WTF/IncludedLevel2', "== Level2Heading2 ==\n11111\n== Level2Heading2 ==\n22222" );
        $this->editPage( 'WTF/IncludedLevel1', "== IncludedLevel1 ==\n{{:WTF/IncludedLevel2}}" );
        // Добавляем триггер auto_shift на самый верхний уровень, чтобы тест точно сработал
        $this->editPage( 'TestShift', "{{#vardefine:auto_shift|1}}\n== TopLevel2 ==\n{{:WTF/IncludedLevel1}}" );
    }

    public function testLocalParameterShiftsHeadings() {
        $services = $this->getServiceContainer();
        $title = $services->getTitleFactory()->newFromText( 'TestArticleLocal' );
        $page = $services->getWikiPageFactory()->newFromTitle( $title );
        
        $parserOptions = ParserOptions::newFromAnon();
        $html = $services->getContentRenderer()->getParserOutput( $page->getContent(), $title, null, $parserOptions )->getText();
        
        $this->assertMatchesRegularExpression( '/<h3[^>]*>.*?Заголовок в B.*?<\/h3>/', $html, 'Локальный параметр должен активировать сдвиг' );
        $this->assertStringNotContainsString( 'shift_headings', $html, 'Технический параметр не должен просочиться в HTML' );
    }

    public function testGlobalVariableShiftsHeadings() {
        $services = $this->getServiceContainer();
        $title = $services->getTitleFactory()->newFromText( 'TestArticleGlobal' );
        $page = $services->getWikiPageFactory()->newFromTitle( $title );
        
        $parserOptions = ParserOptions::newFromAnon();
        $html = $services->getContentRenderer()->getParserOutput( $page->getContent(), $title, null, $parserOptions )->getText();
        
        $this->assertMatchesRegularExpression( '/<h4[^>]*>.*?Заголовок в B.*?<\/h4>/', $html, 'Глобальная переменная должна активировать сдвиг адаптивно (+2 уровня)' );
    }

    public function testThreeLevelTransclusion() {
        $services = $this->getServiceContainer();
        $title = $services->getTitleFactory()->newFromText( 'TestShift' );
        $page = $services->getWikiPageFactory()->newFromTitle( $title );
        
        $parserOptions = ParserOptions::newFromAnon();
        $html = $services->getContentRenderer()->getParserOutput( $page->getContent(), $title, null, $parserOptions )->getText();
        
        // Родитель TopLevel2 это <h2>. 
        // Значит IncludedLevel1 должен стать <h3>
        $this->assertMatchesRegularExpression( '/<h3[^>]*>.*?IncludedLevel1.*?<\/h3>/', $html, 'Уровень 2 (IncludedLevel1) должен стать h3' );
        
        // А Level2Heading2 должен сдвинуться относительно IncludedLevel1 и стать <h4>
        $this->assertMatchesRegularExpression( '/<h4[^>]*>.*?Level2Heading2.*?<\/h4>/', $html, 'Уровень 3 (Level2Heading2) должен стать h4 (сдвиг +2)' );
    }
}