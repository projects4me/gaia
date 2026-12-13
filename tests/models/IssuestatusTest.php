<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Models;

use PHPUnit\Framework\TestCase;
use Gaia\MVC\Models\Issuestatus;
use Phalcon\Di\FactoryDefault;

/**
 * Unit tests for the Issuestatus colour rule: any `#rrggbb` hex colour or
 * null is valid, and the colour is saved lowercase.
 *
 * @author   Rana Nouman <ranamnouman@gmail.com>
 * @package  Gaia\Tests
 * @category Tests
 * @license  http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class IssuestatusTest extends TestCase
{
    /**
     * @var \Phalcon\Di\DiInterface|null The default container before setUp replaced it, put back in tearDown
     */
    private $previousDi;

    /**
     * Phalcon 5 models need a DI container with the models manager, and the model
     * reads its table name from the metadata manager when it is built.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();
        $this->previousDi = FactoryDefault::getDefault();
        $di = new FactoryDefault();
        $di->setShared('metaManager', new class {
            public function getModelMeta($model)
            {
                return ['tableName' => 'issue_statuses'];
            }
        });
        FactoryDefault::setDefault($di);
    }

    /**
     * Put the suite's default container back: this one has no db and a stub
     * metaManager, so tests that run after it would fail.
     *
     * @return void
     */
    protected function tearDown(): void
    {
        if ($this->previousDi !== null) {
            FactoryDefault::setDefault($this->previousDi);
        } else {
            FactoryDefault::reset();
        }
        parent::tearDown();
    }

    /**
     * Any 6-digit hex colour, in either case, and null are valid.
     *
     * @return void
     */
    public function testHexColorsAndNullAreValid()
    {
        foreach (['#80b5d3', '#1a2b3c', '#1A2B3C', '#000000', '#FFFFFF', null] as $color) {
            $this->assertTrue(Issuestatus::isValidColor($color), var_export($color, true));
        }
    }

    /**
     * Colour names, short or malformed hex and CSS functions are rejected.
     *
     * @return void
     */
    public function testOtherValuesAreInvalid()
    {
        $invalid = ['', 'red', '#fff', '#12345g', '1a2b3c', '#1a2b3c4', '#1a2b3c ', "#1a2b3c\n", 'url(x)', 'rgb(1,2,3)', 123456, []];

        foreach ($invalid as $color) {
            $this->assertFalse(Issuestatus::isValidColor($color), var_export($color, true));
        }
    }

    /**
     * A valid colour is lowercased before it is saved.
     *
     * @return void
     */
    public function testColorIsSavedLowercase()
    {
        $status = new Issuestatus();
        $status->color = '#1A2B3C';

        $this->assertTrue($status->beforeValidation());
        $this->assertSame('#1a2b3c', $status->color);
    }

    /**
     * A save with an invalid colour is refused with a message on `color`.
     *
     * @return void
     */
    public function testInvalidColorIsNotSaved()
    {
        $status = new Issuestatus();
        $status->color = 'red';

        $this->assertFalse($status->beforeValidation());
        $this->assertSame('color', $status->getMessages()[0]->getField());
    }

    /**
     * Dark and light, in any case, are valid label text colours.
     *
     * @return void
     */
    public function testDarkAndLightTextColorsAreValid()
    {
        foreach (['dark', 'light', 'Dark', 'LIGHT'] as $textColor) {
            $this->assertTrue(Issuestatus::isValidTextColor($textColor), var_export($textColor, true));
        }
    }

    /**
     * Null, colour names, hex colours, "auto" and other values are not label text colours.
     *
     * @return void
     */
    public function testOtherTextColorsAreInvalid()
    {
        $invalid = [null, '', 'black', 'white', '#000000', '#ffffff', 'auto', 'darker', ' dark', "dark\n", 1, true, []];

        foreach ($invalid as $textColor) {
            $this->assertFalse(Issuestatus::isValidTextColor($textColor), var_export($textColor, true));
        }
    }

    /**
     * A valid label text colour is lowercased before it is saved.
     *
     * @return void
     */
    public function testTextColorIsSavedLowercase()
    {
        $status = new Issuestatus();
        $status->textColor = 'Dark';

        $this->assertTrue($status->beforeValidation());
        $this->assertSame('dark', $status->textColor);
    }

    /**
     * A status saved without a label text colour, or with a null one (saved before
     * the default existed), gets the default light.
     *
     * @return void
     */
    public function testMissingTextColorDefaultsToLight()
    {
        $unset = new Issuestatus();
        $unset->color = '#80B5D3';
        $empty = new Issuestatus();
        $empty->textColor = null;

        $this->assertTrue($unset->beforeValidation());
        $this->assertSame('#80b5d3', $unset->color);
        $this->assertSame('light', $unset->textColor);
        $this->assertTrue($empty->beforeValidation());
        $this->assertSame('light', $empty->textColor);
    }

    /**
     * A save with an invalid label text colour is refused with a message on `textColor`.
     *
     * @return void
     */
    public function testInvalidTextColorIsNotSaved()
    {
        $status = new Issuestatus();
        $status->color = '#1a2b3c';
        $status->textColor = 'black';

        $this->assertFalse($status->beforeValidation());
        $this->assertSame('textColor', $status->getMessages()[0]->getField());
    }
}
