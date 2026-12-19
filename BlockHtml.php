<?php
declare(strict_types=1);

/** Small, inert HTML subset for administrator-authored sidebar content.
 * Parse a well-formed fragment, then build fresh output from allowed nodes.
 * The input DOM is never serialized into the page. */
final class BlockHtml {
    private const FLOW=['div','p','h3','h4','blockquote','ul','ol','li','pre','hr'];
    private const INLINE=['b','i','strong','em','u','s','small','mark','sub','sup','code','kbd','a','br'];

    public static function render(string $source): ?string {
        if (!class_exists(DOMDocument::class) || strlen($source)>16000 || !mb_check_encoding($source,'UTF-8') ||
            mb_strlen($source)>4000 || str_contains($source,"\0") || str_contains($source,'<!') ||
            str_contains($source,'<?') || preg_match('/\sxmlns(?:\s*=|:)/i',$source)) return null;
        // Accept familiar HTML void tags, named entities and URL query strings.
        $source=preg_replace('~<(br|hr)\s*>~i','<$1/>',$source);
        $source=preg_replace_callback('/&(?:#[0-9]{1,8};|#[xX][a-fA-F0-9]{1,6};|[A-Za-z][A-Za-z0-9]{1,32};)?/',
            static fn($m)=>htmlspecialchars(html_entity_decode($m[0],ENT_HTML5|ENT_QUOTES,'UTF-8'),
                ENT_XML1|ENT_QUOTES,'UTF-8'),$source);
        $doc=new DOMDocument();
        $doc->resolveExternals=false;
        $doc->substituteEntities=false;
        $flags=LIBXML_NONET|LIBXML_NOERROR|LIBXML_NOWARNING;
        if (defined('LIBXML_NO_XXE')) $flags|=LIBXML_NO_XXE;
        if (!$doc->loadXML('<div>'.$source.'</div>',$flags) || !$doc->documentElement ||
            !preg_match('/\S/u',$doc->documentElement->textContent)) return null;
        return self::children($doc->documentElement,'div',0,false);
    }

    private static function children(DOMElement $node,string $parent,int $depth,bool $linked): ?string {
        if ($depth>16) return null;
        $out='';
        $list=$parent==='ul' || $parent==='ol';
        foreach ($node->childNodes as $child) {
            if ($child->nodeType===XML_TEXT_NODE) {
                if ($list && trim($child->nodeValue)!=='') return null;
                $out.=htmlspecialchars($child->nodeValue,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
                continue;
            }
            if (!($child instanceof DOMElement) || $child->namespaceURI!==null) return null;
            $tag=strtolower($child->tagName);
            if ($list!==($tag==='li')) return null;
            if (in_array($tag,self::FLOW,true)) {
                if (!$list && !in_array($parent,['div','li','blockquote'],true)) return null;
            } elseif (!in_array($tag,self::INLINE,true)) return null;
            $attributes='';
            if ($tag==='a') {
                $href=$child->getAttribute('href');
                if ($linked || $child->attributes->length!==1 || $href==='' || !blockDestinationValid($href) ||
                    !preg_match('~^https://~i',$href) || preg_match('/[\x00-\x20\x7f]/',$href)) return null;
                $attributes=' href="'.htmlspecialchars($href,ENT_QUOTES,'UTF-8').'" rel="nofollow noopener noreferrer"';
            } elseif ($child->hasAttributes()) return null;
            if ($tag==='br' || $tag==='hr') {
                if ($child->hasChildNodes()) return null;
                $out.='<'.$tag.'>';
                continue;
            }
            $content=self::children($child,$tag,$depth+1,$linked || $tag==='a');
            if ($content===null) return null;
            $out.='<'.$tag.$attributes.'>'.$content.'</'.$tag.'>';
        }
        return $out;
    }
}
