<?php

/*
 * This file is part of the Ampersand backend framework.
 *
 */

namespace Ampersand\Misc;

use Ampersand\Exception\InvalidConfigurationException;
use Ampersand\Misc\Extension;
use Ampersand\Misc\Door;
use Ampersand\Model;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Serializer\Encoder\YamlEncoder;
use Symfony\Component\Serializer\Encoder\JsonEncoder;
use Symfony\Component\Serializer\Encoder\JsonDecode;
use Psr\Log\LoggerInterface;

/**
 *
 * @author Michiel Stornebrink (https://github.com/Michiel-s)
 *
 */
class Settings
{
    /**
     * Mapping from environment variables to configuration settings
     * If specified as bool, the environment var string is transformed into a boolean value
     * !!! NOTE: update README.md in config folder when adding new environment variables
     */
    const ENV_VAR_CONFIG_MAP = [
        'AMPERSAND_DEBUG_MODE' => [
            'key' => 'global.debugMode',
            'bool' => true
        ],
        'AMPERSAND_PRODUCTION_MODE' => [
            'key' => 'global.productionEnv',
            'bool' => true
        ],
        // Key with which a machine (e.g. a deployment pipeline) reaches the administrative
        // endpoints while the application runs in production mode. See Ampersand\Misc\ServiceKey.
        'AMPERSAND_SERVICE_KEY' => [
            'key' => ServiceKey::SETTING,
            'bool' => false
        ],
        'AMPERSAND_DBHOST' => [
            'key' => 'mysql.dbHost',
            'bool' => false
        ],
        'AMPERSAND_DBNAME' => [
            'key' => 'mysql.dbName',
            'bool' => false
        ],
        // The databases of the other contexts that this context reaches: <name in the model>=<database name on the server>;...
        'AMPERSAND_CONTEXT_DBNAMES' => [
            'key' => 'mysql.contextDatabases',
            'bool' => false
        ],
        'AMPERSAND_DBUSER' => [
            'key' => 'mysql.dbUser',
            'bool' => false
        ],
        'AMPERSAND_DBPASS' => [
            'key' => 'mysql.dbPass',
            'bool' => false
        ],
        'AMPERSAND_SERVER_URL' => [
            'key' => 'global.serverURL',
            'bool' => false
        ],
        'AMPERSAND_DATA_DIR' => [
            'key' => 'global.dataPath',
            'bool' => false
        ],
        // Enable import-bootstrap mode from the environment (complements the compiler's
        // defer flag): the prototype boots locked into the import screen. See OK-09.
        'AMPERSAND_IMPORT_MODE' => [
            'key' => 'global.importMode',
            'bool' => true
        ],
        // 'auto', 'true' or 'false', so it stays a string; Session::cookieParams() interprets it
        'AMPERSAND_SESSION_COOKIE_SECURE' => [
            'key' => 'session.cookieSecure',
            'bool' => false
        ],
        // The interface that lists the interfaces a session may open, instead of the interfaces of
        // its one active role. With the door, it lets access follow every allowed role (OK-34).
        'AMPERSAND_ACCESSIBLE_INTERFACES_IFC' => [
            'key' => 'rbac.accessibleInterfacesIfcId',
            'bool' => false
        ],
        // The door: roles come from an identity service in front of the application. See OK-32
        // and Ampersand\Misc\Door.
        'AMPERSAND_DOOR' => [
            'key' => Door::SETTING_MODE,
            'bool' => false
        ],
        'AMPERSAND_DOOR_GROUPS_HEADER' => [
            'key' => Door::SETTING_GROUPS_HEADER,
            'bool' => false
        ],
        'AMPERSAND_DOOR_TOKEN_ISSUER' => [
            'key' => Door::SETTING_TOKEN_ISSUER,
            'bool' => false
        ],
        'AMPERSAND_DOOR_TOKEN_AUDIENCE' => [
            'key' => Door::SETTING_TOKEN_AUDIENCE,
            'bool' => false
        ],
        // Comma-separated addresses or address/prefix ranges from which the groups header is believed.
        'AMPERSAND_DOOR_TRUSTED_PROXIES' => [
            'key' => Door::SETTING_TRUSTED_PROXIES,
            'bool' => false
        ],
        // Header in which the proxy passes the subject of the visitor (OK-41).
        'AMPERSAND_DOOR_USER_HEADER' => [
            'key' => Door::SETTING_USER_HEADER,
            'bool' => false
        ],
        // Claims of the visitor that the proxy passes in headers, as claim=Header, comma-separated (OK-41).
        'AMPERSAND_DOOR_CLAIM_HEADERS' => [
            'key' => Door::SETTING_CLAIM_HEADERS,
            'bool' => false
        ]
    ];

    /**
     * Settings whose value is a secret. The value of such a setting is masked in the log,
     * so that a debug log of a deployment does not hand out the credentials it was configured with.
     * Names are lowercase, because setting keys are lowercased before they are stored.
     */
    const SECRET_SETTINGS = [
        'global.servicekey',
        'mysql.dbpass'
    ];

    const COMPILER_VAR_CONFIG_MAP = [
        'compiler.env' => 'compiler.env',
        'compiler.modelHash' => 'compiler.modelHash',
        'compiler.version' => 'compiler.version',
        'global.contextName' => 'global.contextName'
    ];

    /**
     * Logger
     */
    protected LoggerInterface $logger;

    /**
     * Array of all settings
     *
     * Setting keys (e.g. global.debugMode) are case insensitive
     */
    protected array $settings = [];

    /**
     * List of configured extensions
     *
     * @var \Ampersand\Misc\Extension[]
     */
    protected array $extensions = [];

    /**
     * Constructor
     */
    public function __construct(LoggerInterface $logger)
    {
        $this->logger = $logger;
        $this->loadSettingsYamlFile(dirname(__FILE__) . '/defaultSettings.yaml');
    }

    /**
     * Load settings file
     *
     * Use overwriteAllowed to specify if already set settings may be overwritten
     */
    public function loadSettingsFromCompiler(Model $model, bool $overwriteAllowed = true): self
    {
        $filePath = $model->getFilePath('settings');

        $this->logger->info("Loading settings from Ampersand compiler");

        $fileSystem = new Filesystem;
        if (!$fileSystem->exists($filePath)) {
            throw new InvalidConfigurationException("Cannot load settings file. Specified path does not exist: '{$filePath}'");
        }

        $decoder = new JsonDecode();
        $compilerSettings = $decoder->decode(file_get_contents($filePath), JsonEncoder::FORMAT);

        // Only the variables mapped in the COMPILER_VAR_CONFIG_MAP are used
        foreach (self::COMPILER_VAR_CONFIG_MAP as $var => $config) {
            $this->set($config, $compilerSettings->{$var}, $overwriteAllowed);
        }
        
        return $this;
    }

    /**
     * Load settings file (yaml format)
     *
     * Use overwriteAllowed to specify if already set settings may be overwritten
     */
    public function loadSettingsYamlFile(string $filePath, bool $overwriteAllowed = true, bool $fileMustExist = true): self
    {
        $fileSystem = new Filesystem;
        if (!$fileSystem->exists($filePath)) {
            if ($fileMustExist) {
                throw new InvalidConfigurationException("Cannot load settings file. Specified path does not exist: '{$filePath}'");
            } else {
                $this->logger->info("Configuration file does not exist: '{$filePath}'");
                return $this;
            }
        }

        $this->logger->info("Loading configuration from {$filePath}");

        $encoder = new YamlEncoder();
        $file = $encoder->decode(file_get_contents($filePath), YamlEncoder::FORMAT);

        // Process specified settings
        if (isset($file['settings'])) {
            if (!is_array($file['settings'])) {
                throw new InvalidConfigurationException("Unable to process settings in {$filePath}. List expected, non-list provided.");
            }

            foreach ($file['settings'] as $setting => $value) {
                $this->set($setting, $value, $overwriteAllowed);
            }
        }

        // Process specified extensions
        if (isset($file['extensions'])) {
            if (!is_array($file['extensions'])) {
                throw new InvalidConfigurationException("Unable to process extensions in {$filePath}. List expected, non-list provided.");
            }

            foreach ($file['extensions'] as $extName => $data) {
                $bootstrapFile = isset($data['bootstrap']) ? $this->get('global.absolutePath') . "/" . $data['bootstrap'] : null;
                
                if (isset($data['config'])) {
                    // Reference to another config file
                    if (is_string($data['config'])) {
                        $configFile = $this->get('global.absolutePath') . "/" . $data['config'];
                        $this->loadSettingsYamlFile($configFile, false); // extensions settings are not allowed to overwrite existing settings
                    // Extension config is provided
                    } elseif (is_array($data['config'])) {
                        foreach ($data['config'] as $setting => $value) {
                            $this->set($setting, $value, false);
                        }
                    // Extension config is provided
                    } else {
                        throw new InvalidConfigurationException("Unable to load config for extension '{$extName}' in '{$filePath}'");
                    }
                }

                $this->extensions[] = new Extension($extName, $bootstrapFile);
            }
        }

        // Process additional config files
        if (isset($file['config'])) {
            if (!is_array($file['config'])) {
                throw new InvalidConfigurationException("Unable to process additional config files in {$filePath}. List expected, non-list provided.");
            }

            foreach ($file['config'] as $path) {
                $configFile = $this->get('global.absolutePath') . "/" . $path;
                $this->loadSettingsYamlFile($configFile, true);
            }
        }

        return $this;
    }

    public function loadSettingsFromEnv(): void
    {
        $this->logger->info("Loading env settings");

        foreach (self::ENV_VAR_CONFIG_MAP as $env => $config) {
            $value = getenv($env, true);
            if ($value !== false) {
                // convert to boolean value if needed
                if ($config['bool']) {
                    $value = filter_var($value, FILTER_VALIDATE_BOOLEAN);
                }
                $this->set($config['key'], $value);
            }
        }
    }

    /**
     * Get a specific setting
     */
    public function get(string $setting, mixed $defaultIfNotSet = null): mixed
    {
        $setting = strtolower($setting); // use lowercase

        if (!array_key_exists($setting, $this->settings) && is_null($defaultIfNotSet)) {
            throw new InvalidConfigurationException("Setting '{$setting}' is not specified");
        }

        return $this->settings[$setting] ?? $defaultIfNotSet;
    }

    /**
     * Set a specific setting to a (new) value
     *
     * If overwriteAllowed is set, the value will overwrite any value that is previously set
     * Otherwise, throws exception when setting was already set
     */
    public function set(string $setting, mixed $value = null, bool $overwriteAllowed = true): void
    {
        $setting = strtolower($setting); // use lowercase
        
        if (array_key_exists($setting, $this->settings) && !$overwriteAllowed) {
            throw new InvalidConfigurationException("Setting '{$setting}' is set already; overwrite is not allowed");
        }

        $this->settings[$setting] = $value;

        $loggedValue = in_array($setting, self::SECRET_SETTINGS) ? "'***' (secret)" : var_export($value, true);
        $this->logger->debug("Setting '{$setting}' to " . $loggedValue);
    }

    /**
     * Get list of configured extensions
     *
     * @return \Ampersand\Misc\Extension[]
     */
    public function getExtensions(): array
    {
        return $this->extensions;
    }

    /**********************************************************************************************
     * TYPED GETTERS FOR CERTAIN SETTINGS
     *********************************************************************************************/
    
    /**
     * Return path to data directory including trailing directory separator
     */
    public function getDataDirectory(): string
    {
        $path = $this->get('global.dataPath');

        if (is_null($path)) {
            throw new InvalidConfigurationException("Undefined data directory. Please set value for 'global.dataPath'");
        }

        $fs = new Filesystem();
        if (!$fs->isAbsolutePath($path)) {
            throw new InvalidConfigurationException("Data path must be an absolute path to a directory. Configured value for 'global.dataPath' is '{$path}'");
        }

        // Check that path is really a directory and exists
        if (!is_dir($path)) {
            // Try to create the directory
            if (!mkdir($path, 0777, true)) {
                throw new InvalidConfigurationException("Specified data directory '{$path}' is not a directory, cannot be created or is not accessible");
            }
        }

        $path = rtrim($path, '\\/') . DIRECTORY_SEPARATOR;

        return $path;
    }
}
