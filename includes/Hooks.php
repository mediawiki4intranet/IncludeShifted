<?php
namespace IncludeShifted;

class Hooks {
    // ХУК 1: Перехватываем стандартные трансклюзии ДО их раскрытия парсером
    public static function onParserBeforeInternalParse( $parser, &$text, $stripState ) {
        if ( !is_string($text) ) return true;

        // 1. Проверяем наличие глобального триггера в статье
        $globalAutoShift = false;
        $config = \MediaWiki\MediaWikiServices::getInstance()->getMainConfig();
        $globalAutoShift = $config->get('AutoHeadShift');

        // Проверяем наличие локального триггера в статье
        if ( preg_match( '/\{\{#vardefine:\s*auto_shift\s*\|\s*1\s*\}\}/i', $text ) || 
                stripos( $text, '__AUTOSHIFT__' ) !== false ) {
            $globalAutoShift = true;
        }

        // 2. Ищем конструкции {{:Статья}}
        if ( strpos( $text, '{{:' ) !== false ) {
            // Регулярка захватывает либо УЖЕ созданную нами обертку (чтобы пропустить её), либо чистый вызов шаблона
            $text = preg_replace_callback( '/(<div class="mw-adaptive-wrapper"[^>]*>.*?)|(\{\{:\s*([^}|]+)(.*?)\}\})/is', function($m) use ($globalAutoShift) {
                
                if ( !empty($m[1]) ) {
                    return $m[1]; // Этот шаблон уже обернут нами ранее, не трогаем!
                }
                
                $fullTemplate = $m[2];
                $titleText = trim( $m[3] );
                $params = $m[4]; 
                
                // Проверяем локальный параметр
                $hasLocalShift = preg_match( '/\|\s*shift_headings\s*=\s*1\b/i', $params );

                if ( $globalAutoShift || $hasLocalShift ) {
                    // Вырезаем технический параметр, чтобы он не ушел внутрь включаемой статьи как переменная {{{shift_headings}}}
                    if ( $hasLocalShift ) {
                        $params = preg_replace( '/\|\s*shift_headings\s*=\s*1\b/i', '', $params );
                    }
                    
                    $id = uniqid();
                    // Оборачиваем шаблон в уникальный div. \n гарантируют, что он отрендерится как блочный элемент
                    return "\n<div class=\"mw-adaptive-wrapper\" id=\"mw-adapt-{$id}\">\n{{:" . $titleText . $params . "}}\n</div>\n\n";
                }

                return $fullTemplate; 
            }, $text );
        }
        
        return true;
    }

    // ХУК 2: Адаптивный сдвиг в готовом HTML
    public static function onParserAfterParse( $parser, &$text, $stripState ) {
        if ( strpos( $text, 'mw-adaptive-wrapper' ) === false ) return true;

        // Ищем наши уникальные блоки строго от тега до закрывающего комментария
        $pattern = '/<div class="mw-adaptive-wrapper" id="mw-adapt-([a-z0-9]+)">\s*(.*?)<\/div>\s*/is';
        
        // Цикл позволяет корректно обрабатывать последовательные и вложенные включения
        while ( preg_match( $pattern, $text ) ) {
            $text = preg_replace_callback( $pattern, function($m) use (&$text) {
                $fullMatch = $m[0];
                $wrapperContent = $m[2]; // Это чистый отрендеренный HTML внутри обертки
                
                // Находим позицию текущего блока в документе, чтобы посмотреть, что было ДО него
                $startPos = strpos( $text, $fullMatch ); 
                
                // Ищем ближайший заголовок ДО нашей трансклюзии (это и есть уровень родительского раздела)
                $parentLevel = 1; 
                if ( preg_match_all( '/<h([1-6])\b[^>]*>/i', substr( $text, 0, $startPos ), $matches ) ) {
                    $parentLevel = (int) end( $matches[1] ); // Берем последний найденный
                }

                // Ищем самый крупный заголовок ВНУТРИ трансклюзии
                $childLevel = 6;
                $hasHeadings = false;
                if ( preg_match_all( '/<h([1-6])\b[^>]*>/i', $wrapperContent, $childMatches ) ) {
                    foreach ( $childMatches[1] as $lvl ) {
                        $childLevel = min( $childLevel, (int)$lvl );
                        $hasHeadings = true;
                    }
                }

                if ( $hasHeadings ) {
                    // Вычисляем сдвиг: самый крупный заголовок внутри должен стать на 1 уровень ниже родителя
                    $shiftDelta = ($parentLevel + 1) - $childLevel;

                    if ( $shiftDelta !== 0 ) {
                        // 1. Сдвигаем сами теги <hN> -> <hM>
                        $wrapperContent = preg_replace_callback( '/(<h)([1-6])(\b[^>]*>)(.*?)(<\/h)\2(>)/is', function($hm) use ($shiftDelta) {
                            $newLvl = min( 6, max( 1, (int)$hm[2] + $shiftDelta ) );
                            return $hm[1] . $newLvl . $hm[3] . $hm[4] . $hm[5] . $newLvl . $hm[6];
                        }, $wrapperContent );
                        
                        // 2. Сдвигаем классы mw-headingN (для новых скинов вроде Vector 2022)
                        $wrapperContent = preg_replace_callback( '/(class="[^"]*mw-heading)([1-6])([^"]*")/is', function($hm) use ($shiftDelta) {
                            $newLvl = min( 6, max( 1, (int)$hm[2] + $shiftDelta ) );
                            return $hm[1] . $newLvl . $hm[3];
                        }, $wrapperContent );
                    }
                }

                // Возвращаем контент БЕЗ обертки. Следов вмешательства не остается.
                return $wrapperContent;
            }, $text, 1 ); // Делаем строго по 1 замене за проход для идеальной точности $startPos
        }

        return true;
    }
}