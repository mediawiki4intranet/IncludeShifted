<?php
namespace IncludeShifted;

class Hooks {
    // ХУК 1: Перехватываем стандартные трансклюзии ДО их раскрытия парсером
    public static function onParserBeforeInternalParse( $parser, &$text, $stripState ) {
        if ( !is_string($text) ) return true;

        // 1. Проверяем наличие глобального триггера в статье
        $config = \MediaWiki\MediaWikiServices::getInstance()->getMainConfig();
        $globalAutoShift = $config->get('AutoHeadShift');

        // Проверяем наличие локального триггера в статье
        if ( preg_match( '/\{\{#vardefine:\s*auto_shift\s*\|\s*1\s*\}\}/i', $text ) || 
             stripos( $text, '__AUTOSHIFT__' ) !== false ) {
            $globalAutoShift = true;
        }

        // 2. Ищем конструкции {{:Статья}} с поддержкой ЛЮБОЙ вложенности через PCRE рекурсию
        if ( strpos( $text, '{{:' ) !== false ) {
            $pattern = '/(<div class="mw-adaptive-wrapper"[^>]*>.*?<span id="mw-adapt-end-[a-z0-9]+"><\/span>\s*<\/div>)|(\{\{:\s*((?:[^{}]++|\{(?!\{)|\}(?!\})|\{\{(?3)\}\})*)\}\})/is';
            
            $text = preg_replace_callback( $pattern, function($m) use ($globalAutoShift) {
                
                // Если мы уже обернули этот кусок (защита от двойного парсинга)
                if ( !empty($m[1]) ) {
                    return $m[1]; 
                }
                
                $fullTemplate = $m[2];
                $innerContent = $m[3]; // Здесь теперь безопасно лежит `{{PAGENAME}}/Why` целиком!
                
                // Проверяем локальный параметр
                $hasLocalShift = preg_match( '/\|\s*shift_headings\s*=\s*1\b/i', $innerContent );

                if ( $globalAutoShift || $hasLocalShift ) {
                    // Вырезаем технический параметр, чтобы он не ушел внутрь включаемой статьи
                    if ( $hasLocalShift ) {
                        $innerContent = preg_replace( '/\|\s*shift_headings\s*=\s*1\b\s*/i', '', $innerContent );
                    }
                    
                    $id = uniqid();
                    // Оборачиваем шаблон в уникальный div и ставим бронебойный span в конце
                    return "\n<div class=\"mw-adaptive-wrapper\" id=\"mw-adapt-{$id}\">\n{{:{$innerContent}}}\n<span id=\"mw-adapt-end-{$id}\"></span>\n</div>\n";
                }

                return $fullTemplate; 
            }, $text );
        }
        
        return true;
    }

    // ХУК 2: Адаптивный сдвиг в готовом HTML
    public static function onParserAfterParse( $parser, &$text, $stripState ) {
        if ( strpos( $text, 'mw-adaptive-wrapper' ) === false ) return true;

        // Ищем наши уникальные блоки от тега до невидимого span (это гарантирует точность даже при вложенных div)
        $pattern = '/<div class="mw-adaptive-wrapper" id="mw-adapt-([a-z0-9]+)">\s*(.*?)<span id="mw-adapt-end-\1"><\/span>\s*<\/div>/is';
        
        while ( preg_match( $pattern, $text ) ) {
            $text = preg_replace_callback( $pattern, function($m) use (&$text) {
                $fullMatch = $m[0];
                $wrapperContent = $m[2]; 
                
                $startPos = strpos( $text, $fullMatch ); 
                
                // Ищем ближайший заголовок ДО нашей трансклюзии (родитель)
                $parentLevel = 1; 
                if ( preg_match_all( '/<h([1-6])\b[^>]*>/i', substr( $text, 0, $startPos ), $matches ) ) {
                    $parentLevel = (int) end( $matches[1] ); 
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
                    // Вычисляем дельту сдвига
                    $shiftDelta = ($parentLevel + 1) - $childLevel;

                    if ( $shiftDelta !== 0 ) {
                        // 1. Сдвигаем сами теги <hN>
                        $wrapperContent = preg_replace_callback( '/(<h)([1-6])(\b[^>]*>)(.*?)(<\/h)\2(>)/is', function($hm) use ($shiftDelta) {
                            $newLvl = min( 6, max( 1, (int)$hm[2] + $shiftDelta ) );
                            return $hm[1] . $newLvl . $hm[3] . $hm[4] . $hm[5] . $newLvl . $hm[6];
                        }, $wrapperContent );
                        
                        // 2. Сдвигаем классы mw-headingN (для новых скинов MediaWiki)
                        $wrapperContent = preg_replace_callback( '/(class="[^"]*mw-heading)([1-6])([^"]*")/is', function($hm) use ($shiftDelta) {
                            $newLvl = min( 6, max( 1, (int)$hm[2] + $shiftDelta ) );
                            return $hm[1] . $newLvl . $hm[3];
                        }, $wrapperContent );
                    }
                }

                // Возвращаем контент БЕЗ обертки
                return $wrapperContent;
            }, $text, 1 ); 
        }

        return true;
    }
}