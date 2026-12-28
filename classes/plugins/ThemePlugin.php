<?php

/**
 * @file classes/plugins/ThemePlugin.php
 *
 * Copyright (c) 2014-2021 Simon Fraser University
 * Copyright (c) 2003-2021 John Willinsky
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class ThemePlugin
 *
 * @ingroup plugins
 *
 * @brief Abstract class for theme plugins
 */

namespace PKP\plugins;

use APP\core\Application;
use APP\core\Request;
use APP\facades\Repo;
use APP\statistics\StatisticsHelper;
use APP\template\TemplateManager;
use Exception;
use Illuminate\Support\Facades\Cache;
use PKP\config\Config;
use PKP\context\Context;
use PKP\core\Core;
use PKP\core\PKPApplication;
use PKP\core\PKPSessionGuard;
use PKP\core\traits\LocalizedData;
use PKP\db\DAORegistry;

define('LESS_FILENAME_SUFFIX', '.less');
define('THEME_OPTION_PREFIX', 'themeOption_');

abstract class ThemePlugin extends LazyLoadPlugin
{
    use LocalizedData;

    /**
     * Collection of styles
     *
     * @see self::_registerStyles
     *
     * @var array $styles
     */
    public $styles = [];

    /**
     * Collection of scripts
     *
     * @see self::_registerScripts
     *
     * @var array $scripts
     */
    public $scripts = [];

    /**
     * Theme-specific options
     *
     * @var array $options
     */
    public $options = [];

    /**
     * Theme-specific navigation menu areas
     *
     * @var array $menuAreas
     */
    public $menuAreas = [];

    /**
     * Parent theme (optional)
     *
     * @var ThemePlugin $parent
     */
    public $parent;

    /**
     * Stored reference to option values
     *
     * A null value indicates that no lookup has occurred. If no options are set,
     * the lookup will assign an empty array.
     *
     * @var null|array; $_optionValues
     */
    protected $_optionValues = null;

    /**
     * Track whether vue.js is required
     *
     * @var ThemePlugin $parent
     */
    protected bool $_isVueRuntimeRequired = false;

    /**
     * @copydoc Plugin::register
     *
     * @param null|mixed $mainContextId
     */
    public function register($category, $path, $mainContextId = null)
    {
        if (!parent::register($category, $path, $mainContextId)) {
            return false;
        }

        // Don't perform any further operations if theme is not currently active
        if (!$this->isActive()) {
            return true;
        }

        // Themes must initialize their functionality after all theme plugins
        // have been loaded in order to make use of parent/child theme
        // relationships
        Hook::add('PluginRegistry::categoryLoaded::themes', $this->themeRegistered(...));
        Hook::add('PluginRegistry::categoryLoaded::themes', $this->initAfter(...));

        // Allow themes to override plugin template files via view name aliasing
        Hook::add('View::resolveName', $this->_overridePluginTemplates(...));

        // Allow themes to override component classes via class name aliasing
        Hook::add('Component::resolveClass', $this->_overrideComponentClass(...));

        return true;
    }

    /**
     * Fire the init() method when a theme is registered
     *
     * @param array $themes List of all loaded themes
     */
    public function themeRegistered($themes)
    {
        // Don't fully initialize the theme until the application is installed, so that
        // there are no requests to the database before it exists
        if (PKPSessionGuard::isSessionDisable()) {
            return;
        }

        $this->init();
    }

    /**
     * The primary method themes should use to add styles, scripts and fonts,
     * or register hooks. This method is only fired for the currently active
     * theme.
     *
     */
    abstract public function init();

    /**
     * Perform actions after the theme has been initialized
     *
     * Registers templates, styles and scripts that have been added by the
     * theme or any parent themes
     */
    public function initAfter()
    {

        $this->_registerTemplates();

        if ($this->isVueRuntimeRequired()) {

            $request = Application::get()->getRequest();
            $templateManager = TemplateManager::getManager($request);
            $templateManager->requiresVueRuntime();
        }

        $this->_registerStyles();
        $this->_registerScripts();
    }

    /**
     * Determine whether or not this plugin is currently active
     *
     * This only returns true if the theme is currently the selected theme
     * in a given context. Use self::getEnabled() if you want to know if the
     * theme is available for use on the site.
     *
     * @return bool
     */
    public function isActive()
    {
        if (PKPSessionGuard::isSessionDisable()) {
            return false;
        }
        $request = Application::get()->getRequest();
        $context = $request->getContext();
        if ($context instanceof Context) {
            $activeTheme = $context->getData('themePluginPath');
        } else {
            $site = $request->getSite();
            $activeTheme = $site->getData('themePluginPath');
        }

        return $activeTheme == basename($this->getPluginPath());
    }

    /**
     * Get the theme that is active in the current context, or the site
     * when there is no context
     */
    public static function getActive(): ?ThemePlugin
    {
        $themes = PluginRegistry::getPlugins('themes') ?: PluginRegistry::loadCategory('themes', true);
        foreach ($themes as $theme) { /** @var ThemePlugin $theme */
            if ($theme->isActive()) {
                return $theme;
            }
        }

        return null;
    }

    /**
     * Whether this theme is the theme with the given name or, unless
     * $includeParents is false, one of its parent themes is
     *
     * @param string $themeName Theme plugin name, e.g. `defaultthemeplugin`
     */
    public function isOrInheritsFrom(string $themeName, bool $includeParents = true): bool
    {
        return $this->getName() === $themeName
            || ($includeParents && $this->parent?->isOrInheritsFrom($themeName));
    }

    /**
     * Add a stylesheet to load with this theme
     *
     * Style paths with a .less extension will be compiled and redirected to
     * the compiled file.
     *
     * @param string $name A name for this stylesheet
     * @param string $style The stylesheet. Should be a path relative to the
     *   theme directory or, if the `inline` argument is included, style data to
     *   be output.
     * @param array $args Optional arguments hash. Supported args:
     *   'context': Whether to load this on the `frontend` or `backend`.
     *      default: `frontend`
     *   'priority': Controls order in which styles are printed
     *   'addLess': Additional LESS files to process before compiling. Array
     *   'addLessVariables': A string containing additional LESS variables to
     *      parse before compiling. Example: "@bg:#000;"
     *   `inline` bool Whether the $style value should be output directly as
     *      style data.
     */
    public function addStyle($name, $style, $args = [])
    {
        // Pass a file path for LESS files
        if (substr($style, (strlen(LESS_FILENAME_SUFFIX) * -1)) === LESS_FILENAME_SUFFIX) {
            $args['style'] = $this->_getBaseDir($style);

            // Pass a URL for other files
        } elseif (empty($args['inline'])) {
            if (isset($args['baseUrl'])) {
                $args['style'] = $args['baseUrl'] . $style;
            } else {
                $args['style'] = $this->_getBaseUrl($style);
            }

            // Leave inlined styles alone
        } else {
            $args['style'] = $style;
        }

        // Generate file paths for any additional LESS files to compile with
        // this style
        if (isset($args['addLess'])) {
            foreach ($args['addLess'] as &$file) {
                $file = $this->_getBaseDir($file);
            }
        }

        $this->styles[$name] = $args;
    }

    /**
     * Modify the params of an existing stylesheet
     *
     * @param string $name The name of the stylesheet to modify
     * @param array $args Parameters to modify.
     *
     * @see self::addStyle()
     */
    public function modifyStyle($name, $args = [])
    {
        $style = &$this->getStyle($name);

        if (empty($style)) {
            return;
        }

        if (isset($args['addLess'])) {
            foreach ($args['addLess'] as &$file) {
                $file = $this->_getBaseDir($file);
            }
        }

        if (isset($args['style']) && !isset($args['inline'])) {
            $args['style'] = substr($args['style'], (strlen(LESS_FILENAME_SUFFIX) * -1)) == LESS_FILENAME_SUFFIX ? $this->_getBaseDir($args['style']) : $this->_getBaseUrl($args['style']);
        }

        $style = array_merge_recursive($style, $args);
    }

    /**
     * Remove a registered stylesheet
     *
     * @param string $name The name of the stylesheet to remove
     *
     * @return bool Whether or not the stylesheet was found and removed.
     */
    public function removeStyle($name)
    {
        if (isset($this->styles[$name])) {
            unset($this->styles[$name]);
            return true;
        }

        return $this->parent ? $this->parent->removeStyle($name) : false;
    }

    /**
     * Get a style from this theme or any parent theme
     *
     * @param string $name The name of the style to retrieve
     *
     * @return array|null Reference to the style or null if not found
     */
    public function &getStyle($name)
    {
        // Search this theme
        if (isset($this->styles[$name])) {
            $style = &$this->styles[$name];
            return $style;
        }

        // If no parent theme, no style was found
        if (!isset($this->parent)) {
            $style = null;
            return $style;
        }

        return $this->parent->getStyle($name);
    }

    /**
     * Add a script to load with this theme
     *
     * @param string $name A name for this script
     * @param string $script The script to be included. Should be path relative
     *   to the theme or, if the `inline` argument is included, script data to
     *   be output.
     * @param array $args Optional arguments hash. Supported args:
     *   `context` string Whether to load this on the `frontend` or `backend`.
     *      default: frontend
     *   `priority` int Controls order in which scripts are printed
     *      default: TemplateManager::STYLE_SEQUENCE_NORMAL
     *   `inline` bool Whether the $script value should be output directly as
     *      script data. Used to pass backend data to the scripts.
     */
    public function addScript($name, $script, $args = [])
    {
        if (!empty($args['inline'])) {
            $args['script'] = $script;
        } elseif (isset($args['baseUrl'])) {
            $args['script'] = $args['baseUrl'] . $script;
        } else {
            $args['script'] = $this->_getBaseUrl($script);
        }

        $this->scripts[$name] = $args;
    }

    /**
     * Modify the params of an existing script
     *
     * @param string $name The name of the script to modify
     * @param array $args Parameters to modify.
     *
     * @see self::addScript()
     */
    public function modifyScript($name, $args = [])
    {
        $script = &$this->getScript($name);

        if (empty($script)) {
            return;
        }

        if (isset($args['path'])) {
            $args['path'] = $this->_getBaseUrl($args['path']);
        }

        $script = array_merge($script, $args);
    }

    /**
     * Remove a registered script
     *
     * @param string $name The name of the script to remove
     *
     * @return bool Whether or not the stylesheet was found and removed.
     */
    public function removeScript($name)
    {
        if (isset($this->scripts[$name])) {
            unset($this->scripts[$name]);
            return true;
        }

        return $this->parent ? $this->parent->removeScript($name) : false;
    }

    /**
     * Get a script from this theme or any parent theme
     *
     * @param string $name The name of the script to retrieve
     *
     * @return array|null Reference to the script or null if not found
     */
    public function &getScript($name)
    {
        // Search this theme
        if (isset($this->scripts[$name])) {
            $style = &$this->scripts[$name];
            return $style;
        }

        // If no parent theme, no script was found
        if (!isset($this->parent)) {
            return;
        }

        return $this->parent->getScript($name);
    }

    /**
     * Add SkipTo.js, a menu to navigate the landmarks and headings of the page
     *
     * @param array $config SkipTo.js configuration options, such as the colours
     *   of the theme. They take precedence over the defaults set here.
     *
     * @see https://skipto-landmarks-headings.github.io/page-script-5/page-script-config.html
     */
    public function addSkipTo(array $config = []): void
    {
        $min = Config::getVar('general', 'enable_minified') ? '.min' : '';
        $this->addScript('skipto', 'skipto' . $min . '.js', [
            'baseUrl' => Application::get()->getRequest()->getBaseUrl() . '/' . PKP_LIB_PATH . '/js/lib/skipto/',
        ]);

        $config = array_merge([
            // Shown only when focused, like the skip links it replaces
            'displayOption' => 'popup',
            'landmarks' => 'main search navigation complementary contentinfo',
            'headings' => 'h1 h2',
            'highlightTarget' => 'smooth',
        ], $config);
        $this->addScript('skipto-config', 'var SkipToConfig = ' . json_encode($config) . ';', ['inline' => true]);
    }

    /**
     * Add a theme option
     *
     * Theme options are added programmatically to the Settings > Website >
     * Appearance form when this theme is activated. Common options are
     * colour and typography selectors.
     *
     * @param string $name Unique name for this setting
     * @param string $type One of the Field* class names
     * @param array $args Optional parameters defining this setting. Some setting
     *   types may accept or require additional arguments.
     *  `label` string Locale key for a label for this field.
     *  `description` string Locale key for a description for this field.
     *  `default` mixed A default value. Default: ''
     */
    public function addOption($name, $type, $args = [])
    {
        if (!empty($this->options[$name])) {
            return;
        }

        // Convert theme option types from before v3.2
        if (in_array($type, ['text', 'colour', 'radio'])) {
            if (isset($args['label'])) {
                $args['label'] = __($args['label']);
            }
            if (isset($args['description'])) {
                $args['description'] = __($args['description']);
            }
            switch ($type) {
                case 'text':
                    $type = 'FieldText';
                    break;
                case 'colour':
                    $type = 'FieldColor';
                    break;
                case 'radio':
                    $type = 'FieldOptions';
                    $args['type'] = 'radio';
                    if (!empty($args['options'])) {
                        $options = [];
                        foreach ($args['options'] as $optionValue => $optionLabel) {
                            $options[] = ['value' => $optionValue, 'label' => __($optionLabel)];
                        }
                        $args['options'] = $options;
                    }
                    break;
            }
        }

        $class = 'PKP\components\forms\\' . $type;
        try {
            $this->options[$name] = new $class($name, $args);
        } catch (Exception $e) {
            $class = 'APP\components\forms\\' . $type;
            try {
                $this->options[$name] = new $class($name, $args);
            } catch (Exception $e) {
                throw new Exception(sprintf(
                    'The %s class was not found for the theme option, %s,  defined by %s or one of its parent themes.',
                    $type,
                    $name,
                    $this->getDisplayName()
                ));
            }
        }
    }

    /**
     * Get the value of an option or default if the option is not set
     *
     * @param string $name The name of the option value to retrieve
     *
     * @return mixed The value of the option. Will return a default if set in
     *  the option config. False if no option exists. Null if no value or default
     *  exists.
     */
    public function getOption($name)
    {
        // Check if this is a valid option
        if (!isset($this->options[$name])) {
            return $this->parent ? $this->parent->getOption($name) : false;
        }

        // Retrieve option values if they haven't been loaded yet
        if (is_null($this->_optionValues)) {
            $context = Application::get()->getRequest()->getContext();
            $contextId = $context ? $context->getId() : \PKP\core\PKPApplication::SITE_CONTEXT_ID;
            $this->_optionValues = $this->getOptionValues($contextId);
        }

        if (isset($this->_optionValues[$name])) {
            return $this->_optionValues[$name];
        }

        // Return a default if no value is set
        if (isset($this->options[$name])) {
            $option = $this->options[$name];
        } elseif ($this->parent) {
            $option = $this->parent->getOption($name);
        }
        return $option->default ?? null;
    }

    /**
     * Get the localized value of an option
     */
    public function getLocalizedOption(string $name, ?string $preferredLocale = null, ?string &$selectedLocale = null): mixed
    {
        return $this->getBestLocalizedData($this->getOption($name), $preferredLocale, $selectedLocale);
    }

    /**
     * Get an option's configuration settings
     *
     * This retrieves option settings for any option attached to this theme or
     * any parent theme.
     *
     * @param string $name The name of the option config to retrieve
     *
     * @return false|array The config array for this option. Or false if no
     *  config is found.
     */
    public function getOptionConfig($name)
    {
        if (isset($this->options[$name])) {
            return $this->options[$name];
        }

        return $this->parent ? $this->parent->getOptionConfig($name) : false;
    }

    /**
     * Get all options' configuration settings.
     *
     * This retrieves a single array containing options settings for this
     * theme and any parent themes.
     *
     * @return array
     */
    public function getOptionsConfig()
    {
        if (!$this->parent) {
            return $this->options;
        }

        return array_merge(
            $this->parent->getOptionsConfig(),
            $this->options
        );
    }

    /**
     * Remove an option
     *
     * @param string $name The name of the option to remove
     *
     * @return bool Whether the option was found and removed
     */
    public function removeOption($name)
    {
        if (isset($this->options[$name])) {
            unset($this->options[$name]);
            return true;
        }

        return $this->parent ? $this->parent->removeOption($name) : false;
    }

    /**
     * Get all option values
     *
     * This retrieves a single array containing option values for this theme
     * and any parent themes.
     *
     * @return array
     */
    public function getOptionValues(?int $contextId)
    {
        /** @var PluginSettingsDAO */
        $pluginSettingsDAO = DAORegistry::getDAO('PluginSettingsDAO');

        $return = [];
        $values = $pluginSettingsDAO->getPluginSettings($contextId, $this->getName());
        foreach ($this->options as $optionName => $optionConfig) {
            $value = $values[$optionName] ?? null;
            // Convert values stored in the db to the type of the default value
            if ($value !== null && $optionConfig->default !== null) {
                switch (gettype($optionConfig->default)) {
                    case 'boolean':
                        $value = !$value || $value === 'false' ? false : true;
                        break;
                    case 'integer':
                        $value = (int) $value;
                        break;
                    case 'array':
                        try {
                            $value = json_decode((string) $value, true, flags: JSON_THROW_ON_ERROR);
                        } catch (Exception) {
                            // FIXME: pkp/pkp-lib#6250 Remove after 3.3.x upgrade code is removed (see also pkp/pkp-lib#5772)
                            $value = unserialize($value);
                        }
                        $value = is_array($value) ? $value : [];
                        break;
                }
            }
            // If the value isn't null and it's a multilingual field, then we must ensure it's an array
            if ($optionConfig->isMultilingual && $value !== null && !is_array($value)) {
                try {
                    $value = json_decode((string) $value, true, flags: JSON_THROW_ON_ERROR);
                } catch (Exception) {
                    // FIXME: pkp/pkp-lib#6250 Remove after 3.3.x upgrade code is removed (see also pkp/pkp-lib#5772)
                    $value = unserialize($value);
                }
                $value = is_array($value) ? $value : [];
            }
            $return[$optionName] = $value;
        }

        if (!$this->parent) {
            return $return;
        }

        return array_merge(
            $this->parent->getOptionValues($contextId),
            $return
        );
    }

    /**
     * Overwrite this function to perform any validation on options before they
     * are saved
     *
     * If this is a child theme, you must call $this->parent->validateOptions() to
     * perform any validation defined on the parent theme.
     *
     * @param array $options Key/value list of options to validate
     * @param string $themePluginPath The theme these options are for
     * @param ?int int $contextId The context these theme options are for, or
     *  Application::SITE_CONTEXT_ID for the site-wide settings.
     * @param Request $request
     *
     * @return array List of errors with option name as the key and the value as
     *  an array of error messages. Example:
     *  [
     *    'color' => [
     *      'This color is too dark for this area and some people will not be able to read it.',
     *    ]
     *  ]
     */
    public function validateOptions($options, $themePluginPath, $contextId, $request)
    {
        return [];
    }

    /**
     * Sanitize and save a theme option
     *
     * @param string $name A unique id for the option to save
     * @param mixed $value The new value to save
     * @param ?int $contextId Optional context id. Defaults to the current
     *  context
     */
    public function saveOption($name, $value, $contextId = null)
    {
        $option = !empty($this->options[$name]) ? $this->options[$name] : null;

        if (is_null($option)) {
            return $this->parent ? $this->parent->saveOption($name, $value, $contextId) : false;
        }

        if (is_null($contextId)) {
            $context = Application::get()->getRequest()->getContext();
            if ($context) {
                $contextId = $context->getId();
            }
        }

        $pluginSettingsDao = DAORegistry::getDAO('PluginSettingsDAO'); /** @var PluginSettingsDAO $pluginSettingsDao */

        // Remove setting row for empty string values (but not all falsy values)
        if ($value === '') {
            $pluginSettingsDao->deleteSetting($contextId, $this->getName(), $name);
        } else {
            $type = $pluginSettingsDao->getType($value);
            $value = $pluginSettingsDao->convertToDb($value, $type);
            $this->updateSetting($contextId, $name, $value, $type);
        }
    }

    /**
     * Register a navigation menu area for this theme
     *
     * @param string|array $menuAreas One or more menu area names
     */
    public function addMenuArea($menuAreas)
    {
        if (!is_array($menuAreas)) {
            $menuAreas = [$menuAreas];
        }

        $this->menuAreas = array_merge($this->menuAreas, $menuAreas);
    }

    /**
     * Remove a registered navigation menu area
     *
     * @param string $menuArea The menu area to remove
     *
     * @return bool Whether or not the menuArea was found and removed.
     */
    public function removeMenuArea($menuArea)
    {
        $index = array_search($menuArea, $this->menuAreas);
        if ($index !== false) {
            array_splice($this->menuAreas, $index, 1);
            return true;
        }

        return $this->parent ? $this->parent->removeMenuArea($menuArea) : false;
    }

    /**
     * Get all menu areas registered by this theme and any parents
     *
     * @param array $existingAreas Any existing menu areas from child themes
     *
     * @return array All menu areas
     */
    public function getMenuAreas($existingAreas = [])
    {
        $existingAreas = array_unique(array_merge($this->menuAreas, $existingAreas));

        return $this->parent ? $this->parent->getMenuAreas($existingAreas) : $existingAreas;
    }

    /**
     * Set a parent theme for this theme
     *
     * @param string $parent Key in the plugin registry for the parent theme
     */
    public function setParent($parent)
    {
        $parent = PluginRegistry::getPlugin('themes', $parent);

        if (!($parent instanceof self)) {
            return;
        }

        $this->parent = $parent;
        $this->parent->init();
    }

    /**
     * Get the root theme
     *
     * Gets the parent theme or any ancestor theme until
     * it finds the root theme in the stack of child themes.
     */
    public function getRootTheme(): ThemePlugin
    {
        if (!isset($this->parent)) {
            return $this;
        }
        return $this->parent->getRootTheme();
    }

    /**
     * Register directories to search for template files
     *
     */
    private function _registerTemplates()
    {
        // Register parent theme template directory
        if (isset($this->parent) && $this->parent instanceof self) {
            $this->parent->_registerTemplates();
        }

        // Register this theme's template directory
        $request = Application::get()->getRequest();
        $templateManager = TemplateManager::getManager($request);
        $templateManager->addTemplateDir($this->_getBaseDir('templates'));

        $this->_registerTemplateResource();
    }

    /**
     * Register stylesheets and font assets
     *
     * Passes styles defined by the theme to the template manager for handling.
     *
     */
    private function _registerStyles()
    {
        if (isset($this->parent)) {
            $this->parent->_registerStyles();
        }

        $request = Application::get()->getRequest();
        $dispatcher = $request->getDispatcher();
        $templateManager = TemplateManager::getManager($request);

        foreach ($this->styles as $name => $data) {
            if (empty($data['style'])) {
                continue;
            }

            // Compile LESS files
            if ($dispatcher && substr($data['style'], (strlen(LESS_FILENAME_SUFFIX) * -1)) == LESS_FILENAME_SUFFIX) {
                $styles = $dispatcher->url(
                    $request,
                    PKPApplication::ROUTE_COMPONENT,
                    null,
                    'page.PageHandler',
                    'css',
                    null,
                    [
                        'name' => $name,
                    ]
                );
            } else {
                $styles = $data['style'];
            }

            unset($data['style']);

            $templateManager->addStylesheet($name, $styles, $data);
        }
    }

    /**
     * Register script assets
     *
     * Passes scripts defined by the theme to the template manager for handling.
     *
     */
    public function _registerScripts()
    {
        if (isset($this->parent)) {
            $this->parent->_registerScripts();
        }

        $request = Application::get()->getRequest();
        $templateManager = TemplateManager::getManager($request);

        foreach ($this->scripts as $name => $data) {
            $script = $data['script'];
            unset($data['script']);
            $templateManager->addJavaScript($name, $script, $data);
        }
    }

    /**
     * Get the base URL to be used for file paths
     *
     * A base URL for loading LESS/CSS/JS files in <link> elements. It will
     * also be set to the @baseUrl variable before LESS files are compiled so
     * that images and fonts can be located.
     *
     * @param string $path An optional path to append to the base
     *
     * @return string
     */
    public function _getBaseUrl($path = '')
    {
        $request = Application::get()->getRequest();
        $path = empty($path) ? '' : "/{$path}";
        return "{$request->getBaseUrl()}/{$this->getPluginPath()}$path";
    }

    /**
     * Get the base path to be used for file references
     *
     * @param string $path An optional path to append to the base
     *
     * @return string
     */
    public function _getBaseDir($path = '')
    {
        $path = empty($path) ? '' : "/{$path}";
        return Core::getBaseDir() . "/{$this->getPluginPath()}$path";
    }

    /**
     * Check if the passed colour is dark
     *
     * This is a utility function to determine the darkness of a hex colour. This
     * is designed to be used in theme colour options, so that text can be
     * adjusted to ensure it's readable on light or dark backgrounds. You can
     * specify the brightness threshold by passing in a $limit value. Higher
     * values are brighter.
     *
     * Based on: http://stackoverflow.com/a/8468448/1723499
     *
     * @since 0.1
     */
    public function isColourDark(string $color, $limit = 130)
    {
        return $this->getColourBrightness($color) <= $limit;
    }

    /**
     * Get the brightness of a color
     *
     * @see self::isColourDark()
     * @return float 0 = black, 256 = white
     */
    public function getColourBrightness(string $color) : float
    {
        $color = str_replace('#', '', $color);
        $r = hexdec(substr($color, 0, 2));
        $g = hexdec(substr($color, 2, 2));
        $b = hexdec(substr($color, 4, 2));
        return sqrt(
            $r * $r * .241 +
            $g * $g * .691 +
            $b * $b * .068
        );
    }

    /**
     * Get usage stats chart data for Vue component consumption
     */
    public function getUsageStatsChartData(int $submissionId): array
    {
        $chartType = $this->getOption('displayStats');
        if ($chartType === false) {
            $chartType = 'line';
        }
        return [
            'chartType' => $chartType,
            'statsData' => $this->getAllDownloadsStats($submissionId),
            'monthLabels' => explode(' ', __('plugins.themes.default.displayStats.monthInitials')),
            'noStatsMessage' => __('plugins.themes.default.displayStats.noStats'),
        ];
    }

    /**
     * Add usage statistics graph to submission view page
     */
    public function displayUsageStatsGraph(int $submissionId): void
    {
        $this->addUsageStatsJavascriptData($this->getAllDownloadsStats($submissionId), $submissionId);
        $this->loadChartJavascript();
    }

    /**
     * Add submission's monthly statistics data to the script data output for graph display
     */
    protected function addUsageStatsJavascriptData(array $statsByMonth, int $submissionId): void
    {
        // Initialize the name space
        $script_data = 'var pkpUsageStats = pkpUsageStats || {};';
        $script_data .= 'pkpUsageStats.data = pkpUsageStats.data || {};';
        $script_data .= 'pkpUsageStats.data.Submission = pkpUsageStats.data.Submission || {};';
        $namespace = 'Submission[' . $submissionId . ']';
        $script_data .= 'pkpUsageStats.data.' . $namespace . ' = ' . json_encode($statsByMonth) . ';';

        $request = Application::get()->getRequest();
        $templateMgr = TemplateManager::getManager($request);
        $templateMgr->addJavaScript(
            'pkpUsageStatsData',
            $script_data,
            [
                'inline' => true,
                'contexts' => $this->getSubmissionViewContext(),
            ]
        );
    }

    /**
     * Load JavaScript assets for usage statistics display and pass data to the scripts
     */
    protected function loadChartJavascript(): void
    {
        $request = Application::get()->getRequest();
        $templateMgr = TemplateManager::getManager($request);

        // Register Chart.js on the frontend article view
        $templateMgr->addJavaScript(
            'chartJS',
            $request->getBaseUrl() . '/js/build/chart.js/chart.umd.js',
            [
                'contexts' => $this->getSubmissionViewContext(),
            ]
        );

        // Add locale and configuration data
        $chartType = $this->getOption('displayStats');
        $script_data = 'var pkpUsageStats = pkpUsageStats || {};';
        $script_data .= 'pkpUsageStats.locale = pkpUsageStats.locale || {};';
        $script_data .= 'pkpUsageStats.locale.months = ' . json_encode(explode(' ', __('plugins.themes.default.displayStats.monthInitials'))) . ';';
        $script_data .= 'pkpUsageStats.locale.lastYear = ' . json_encode(__('plugins.themes.default.displayStats.lastYear')) . ';';
        $script_data .= 'pkpUsageStats.locale.allTime = ' . json_encode(__('plugins.themes.default.displayStats.allTime')) . ';';
        $script_data .= 'pkpUsageStats.config = pkpUsageStats.config || {};';
        $script_data .= 'pkpUsageStats.config.chartType = ' . json_encode($chartType) . ';';

        $templateMgr->addJavaScript(
            'pkpUsageStatsConfig',
            $script_data,
            [
                'inline' => true,
                'contexts' => $this->getSubmissionViewContext(),
            ]
        );

        // Register the JS which initializes the chart
        $templateMgr->addJavaScript(
            'usageStatsFrontend',
            $request->getBaseUrl() . '/lib/pkp/js/usage-stats-chart.js',
            [
                'contexts' => $this->getSubmissionViewContext(),
            ]
        );
    }

    /**
     * Retrieve download metrics for the given submission
     */
    protected function getAllDownloadsStats(int $submissionId): array
    {
        $data = Cache::remember("downloadStats-{$submissionId}", 60 * 60 * 24, fn () => $this->downloadStatsCacheMiss($submissionId));
        $statsByMonth = [];
        $totalDownloads = 0;
        foreach ($data as $monthlyDownloadStats) {
            [$year, $month] = explode('-', $monthlyDownloadStats['date']);
            $month = ltrim($month, '0');
            $statsByMonth[$year][$month] = $monthlyDownloadStats['value'];
            $totalDownloads += $monthlyDownloadStats['value'];
        }
        return [
            'data' => $statsByMonth,
            'label' => __('common.allDownloads'),
            'color' => $this->getUsageStatsDisplayColor(REALLY_BIG_NUMBER),
            'total' => $totalDownloads
        ];
    }

    /**
     * Callback to fill cache with submission's download usage statistics data.
     */
    public function downloadStatsCacheMiss(int $submissionId): array
    {
        $request = Application::get()->getRequest();
        $submission = Repo::submission()->get($submissionId);
        $params = [
            'contextIds' => [$request->getContext()->getId()],
            'submissionIds' => [$submissionId],
            'assocTypes' => [Application::ASSOC_TYPE_SUBMISSION_FILE],
            'timelineInterval' => StatisticsHelper::STATISTICS_DIMENSION_MONTH,
        ];

        $originalPublication = $submission->getOriginalPublication();

        if (!$originalPublication) {
            return [];
        }

        if ($earliestDatePublished = $originalPublication->getData('datePublished')) {
            $params['dateStart'] = $earliestDatePublished;
        }

        $statsService = app()->get('publicationStats'); /** @var \App\services\StatsPublicationService $statsService */
        $data = $statsService->getTimeline($params['timelineInterval'], $params);
        return $data;
    }

    /**
     * Return a color RGB code to be used in the usage statistics display graph.
     */
    protected function getUsageStatsDisplayColor(int $num): string
    {
        $hash = md5('color' . $num * 2);
        return hexdec(substr($hash, 0, 2)) . ',' . hexdec(substr($hash, 2, 2)) . ',' . hexdec(substr($hash, 4, 2));
    }

    /**
     * Get the context for inclusion of usage stats display related JavaScripts in the submission view page
     */
    protected function getSubmissionViewContext(): string
    {
        return match (Application::get()->getName()) {
            'ojs2' => 'frontend-article-view',
            'omp' => 'frontend-catalog-book',
            'ops' => 'frontend-preprint-view',
        };
    }

    /**
     * Require vue runtime
     */
    protected function requiresVueRuntime()
    {
        $this->_isVueRuntimeRequired = true;
    }

    /**
     * Check if this theme or any parent them requires the Vue runtime
     */
    public function isVueRuntimeRequired() : bool
    {
        if ($this->_isVueRuntimeRequired) {
            return $this->_isVueRuntimeRequired;
        }
        if ($this->parent) {
            return $this->parent->isVueRuntimeRequired();
        }
        return false;
    }
}
