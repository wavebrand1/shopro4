<?php
declare(strict_types=1);
namespace App\Tests\Unit\Cms;

use App\Cms\Application\PageBuilderSanitizer;
use App\Cms\Application\PageBuilder\CmsPageBuilderComponentProvider;
use App\Cms\Application\PageBuilder\PageBuilderComponentRegistry;
use App\Settings\Application\SettingsProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlSanitizer\HtmlSanitizerInterface;

final class PageTranslationControllerTest extends TestCase
{
 public function testBuilderSanitizerAcceptsColumnSettingsAndNestedComponents():void
 {
  $sanitizer=$this->createMock(HtmlSanitizerInterface::class);
  $sanitizer->expects(self::once())->method('sanitize')->willReturn('<p>Bezpieczna treść</p>');
  $settings=(new \ReflectionClass(SettingsProvider::class))->newInstanceWithoutConstructor();
  (new \ReflectionProperty(SettingsProvider::class,'configuration'))->setValue($settings,['theme'=>'modernize']);
  $registry=(new \ReflectionClass(PageBuilderComponentRegistry::class))->newInstanceWithoutConstructor();
  $components=[];
  foreach((new CmsPageBuilderComponentProvider())->components() as $component)$components[$component->type]=$component;
  (new \ReflectionProperty(PageBuilderComponentRegistry::class,'coreComponents'))->setValue($registry,$components);
  (new \ReflectionProperty(PageBuilderComponentRegistry::class,'settings'))->setValue($registry,$settings);
  $builderSanitizer=new PageBuilderSanitizer($sanitizer,$registry);
  $json='[{"type":"layout_section","data":{"columns":[{"width":70,"components":[1,2]},[{"type":"rich_text","data":{"content":"<script>x</script>"}}]],"widths":[70,30]}}]';

  $result=json_decode($builderSanitizer->sanitize($json),true,64,JSON_THROW_ON_ERROR);

  self::assertSame(70,$result[0]['data']['columns'][0]['width']);
  self::assertSame('<p>Bezpieczna treść</p>',$result[0]['data']['columns'][1][0]['data']['content']);
 }
}
