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

        // --- 4. КЕЙС С ПУСТЫМИ СТРОКАМИ ВОКРУГ ТРАНСКЛЮЗИИ ---
        $this->editPage(
            'WTF/Подстраница для включения',
            "== Level2 Heading2 01 ==\n\n1111111\n\n== Level2 Heading2 02 ==\n\n2222222"
        );
        $this->editPage(
            'TestingShift01',
            "{{#vardefine:auto_shift|1}}\n\n\n== Level1 Heading2 ==\n\n{{:WTF/Подстраница для включения}}\n\n1111"
        );

        // --- 5. ВЫРАВНИВАНИЕ ПО САМОМУ ВЕРХНЕМУ ЗАГОЛОВКУ ВКЛЮЧАЕМОЙ СТРАНИЦЫ ---
        $this->editPage( 'WTF/Level3', "===== Level 3 Heading 5 =====\n1111" );
        $this->editPage(
            'TestingAlignmentOfHeadings',
            "== Level2 Heading2 01 ==\n\n{{:WTF/Level3}}\n\n== Level2 Heading2 02 ==\n\n2222222"
        );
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

    public function testShiftWithBlankLinesAroundTransclusion() {
        $services = $this->getServiceContainer();
        $title = $services->getTitleFactory()->newFromText( 'TestingShift01' );
        $page = $services->getWikiPageFactory()->newFromTitle( $title );

        $parserOptions = ParserOptions::newFromAnon();
        $html = $services->getContentRenderer()->getParserOutput( $page->getContent(), $title, null, $parserOptions )->getText();

        $this->assertMatchesRegularExpression(
            '/<h3[^>]*>.*?Level2 Heading2 01.*?<\/h3>/',
            $html,
            'Первый включенный заголовок должен сдвигаться до h3 даже при пустых строках вокруг трансклюзии'
        );
        $this->assertMatchesRegularExpression(
            '/<h3[^>]*>.*?Level2 Heading2 02.*?<\/h3>/',
            $html,
            'Второй включенный заголовок должен сдвигаться до h3 даже при пустых строках вокруг трансклюзии'
        );
    }

    public function testIncludedHeadingsAlignToParentLevel() {
        $services = $this->getServiceContainer();
        $title = $services->getTitleFactory()->newFromText( 'TestingAlignmentOfHeadings' );
        $page = $services->getWikiPageFactory()->newFromTitle( $title );

        $parserOptions = ParserOptions::newFromAnon();
        $html = $services->getContentRenderer()->getParserOutput( $page->getContent(), $title, null, $parserOptions )->getText();

        $this->assertMatchesRegularExpression(
            '/<h3[^>]*>.*?Level 3 Heading 5.*?<\/h3>/',
            $html,
            'Самый верхний заголовок включаемой страницы должен выравниваться на один уровень ниже родительского раздела'
        );
        $this->assertDoesNotMatchRegularExpression(
            '/<h6[^>]*>.*?Level 3 Heading 5.*?<\/h6>/',
            $html,
            'Включенный заголовок не должен сохранять абсолютный уровень h5 и уезжать в h6'
        );
    }
}
