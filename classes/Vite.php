<?php

namespace OFFLINE\Vite\Classes;

use Cms\Classes\Controller;
use Cms\Classes\Theme;
use Cms\Classes\ThemeManager;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\URL;
use JsonException;
use October\Rain\Support\Arr;
use Illuminate\Support\Collection;
use October\Rain\Support\Facades\File;
use October\Rain\Support\Str;
use October\Rain\Support\Traits\Singleton;
use RuntimeException;

class Vite
{
    use Singleton;

    protected const DEV_SERVER_MARKER = 'hot';

    protected const EXT_JS = ['js', 'js', 'jsx', 'ts', 'tsx'];

    protected const EXT_CSS = ['css', 'styl', 'less', 'sass', 'scss'];

    protected const TYPE_JS = 'js';

    protected const TYPE_CSS = 'css';

    protected Theme $theme;

    protected string $manifestPath;

    protected string $resolvedManifestPath;

    protected string $manifestFilename = 'manifest.json';

    protected Collection $manifestCache;

    protected bool $devServerIncluded = false;

    protected bool $initialized = false;

    protected ?bool $devEnvironment = null;

    protected string $viteHost;

    protected string $outDir;

    /**
     * Initialize the Vite plugin.
     */
    public function init(): void
    {
        $this->theme = ThemeManager::instance()->getActiveTheme();
        $this->manifestPath = Config::get('offline.vite::config.manifest');
        $this->manifestFilename = Config::get('offline.vite::config.manifest_filename');
        $this->outDir = $this->extractOutDir($this->manifestPath, $this->manifestFilename);

        if (!$this->manifestPath) {
            throw new RuntimeException('[OFFLINE.Vite] Set the VITE_MANIFEST env variable to the path of your manifest.json file.');
        }

        // Starting from Vite 5 we need to add the output path to all included files from the dev server.
        $viteHost = rtrim(Config::get('offline.vite::config.host'), '/');
        $outDirWithoutHost = ltrim(parse_url($this->outDir, PHP_URL_PATH), '/');
        $this->viteHost = "{$viteHost}/{$outDirWithoutHost}";

        $this->includeViteDevServer();
    }

    /**
     * Include the Vite dev server in development mode.
     */
    public function includeViteDevServer(): void
    {
        if ($this->isDevEnvironment()) {
            $this->includeDevServer();
        }

        $this->initialized = true;
    }

    /**
     * Include an asset.
     * @param string|array{path: string, render?: boolean} $assets
     * @return string
     */
    public static function includeAssets($assets)
    {
        $assets = Arr::wrap($assets);

        $instance = self::instance();

        $output = [];

        foreach ($assets as $asset) {
            $asset = $instance->normalizeAssetInput($asset);

            $resolved = $instance->resolveAsset($asset);

            if (Arr::get($asset, 'render', true)) {
                $output[] = $resolved->render();
            } else {
                $resolved->include($instance->getController());
            }
        }

        return implode("\n", array_filter($output));
    }

    /**
     * Resolve an asset depending on the current env.
     * @param mixed $asset
     */
    public function resolveAsset($asset)
    {
        $asset = $this->normalizeAssetInput($asset);

        if (!$this->initialized) {
            throw new RuntimeException('[OFFLINE.Vite] Vite is not yet initialized. Something is wrong.');
        }

        if ($this->isDevEnvironment()) {
            return $this->resolveAssetDev($asset)->viaDev();
        }

        return $this->resolveAssetProd($asset)->viaProd();
    }

    /**
     * Resolve a CMS controller.
     *
     * @return Controller
     */
    public function getController()
    {
        return Controller::getController() ?? new Controller();
    }

    /**
     * Include the Vite dev server and all specified assets.
     */
    protected function includeDevServer()
    {
        $controller = $this->getController();

        if (!$this->devServerIncluded) {
            $controller->addJs("{$this->viteHost}/@vite/client", ['type' => 'module']);
            $this->devServerIncluded = true;
        }
    }

    /**
     * Add an asset path from the vite dev server.
     */
    protected function resolveAssetDev(array $asset)
    {
        if ($asset['ext'] === self::TYPE_JS) {
            return Asset::make("{$this->viteHost}/{$asset['path']}", ['type' => 'module'] + $asset)->asJs();
        }

        return Asset::make("{$this->viteHost}/{$asset['path']}", $asset)->asCss();
    }

    /**
     * Resolve an asset path from the manifest.json file.
     * @throws JsonException
     */
    protected function resolveAssetProd(array $assetInput)
    {
        $asset = $this->getManifest()->get($assetInput['path']);

        if (!$asset) {
            throw new RuntimeException(sprintf('[OFFLINE.Vite] Failed to find asset %s in manifest.json', $assetInput['path']));
        }

        if ($assetInput['ext'] === self::TYPE_CSS) {
            return Asset::make("{$this->outDir}/{$asset->file}", $assetInput)->asCss();
        }

        $css = [];

        foreach (array_wrap($asset->css ?? []) as $file) {
            $css[] = "{$this->outDir}/{$file}";
        }

        return Asset::make("{$this->outDir}/{$asset->file}", ['type' => 'module'] + $assetInput, $css)->asJS();
    }

    /**
     * Read the manifest file from disk.
     * Cache for later access.
     */
    protected function getManifest(): Collection
    {
        if (isset($this->manifestCache)) {
            return $this->manifestCache;
        }

        $path = $this->locateManifestPath();

        if (!$path) {
            throw new RuntimeException('[OFFLINE.Vite] Manifest path must be a local path inside your theme directory.');
        }

        return $this->manifestCache = collect(
            json_decode(file_get_contents($path), false, 512, JSON_THROW_ON_ERROR)
        );
    }

    protected function locateManifestPath(): ?string
    {
        if (isset($this->resolvedManifestPath)) {
            return $this->resolvedManifestPath;
        }

        if (!$this->manifestPath) {
            return null;
        }

        $manifestPath = $this->manifestPath;

        for ($i = 0; $i < 2; $i++) {
            $path = "{$this->theme->getPath()}/{$manifestPath}";

            if (File::isLocalPath($path, true)) {
                return $this->resolvedManifestPath = $path;
            }

            if ($this->theme->hasParentTheme()) {
                $path = str_replace($this->theme->getPath(), $this->theme->getParentTheme()->getPath(), $path);
                if (File::isLocalPath($path, true)) {
                    return $this->resolvedManifestPath = $path;
                }
            }

            // Restart the loop again with the new .vite directory added in Vite 5.
            $manifestPath = Str::replaceLast($this->manifestFilename, ".vite/{$this->manifestFilename}", $manifestPath);
        }

        return null;
    }

    /**
     * Extract the output dir from the manifest path.
     * Prepend the theme path.
     */
    protected function extractOutDir(string $manifestPath, string $manifestFileName): string
    {
        $outDir = Str::replaceLast($manifestFileName, '', $manifestPath);

        // Remove the `.vite` folder that was introduced in Vite 5.
        $normalized = Str::replaceLast('.vite', '', $outDir);

        $clean = trim(Str::replace($this->theme->getPath(), '', $normalized), '/');

        $outDir = sprintf('themes/%s/%s', $this->theme->getDirName(), $clean);

        if (!File::isLocalPath($outDir, true) && $this->theme->hasParentTheme()) {
            $outDir = sprintf('themes/%s/%s', $this->theme->getParentTheme()->getDirName(), $clean);
        }

        return URL::to($outDir);
    }

    protected function isDevEnvironment(): bool
    {
        if ($this->devEnvironment !== null) {
            return $this->devEnvironment;
        }

        if ($this->locateManifestPath()) {
            return $this->devEnvironment = false;
        }

        return $this->devEnvironment = $this->locateDevServerMarkerPath() !== null;
    }

    /**
     * Find the hot marker file, written by the `dev-server-marker`
     */
    protected function locateDevServerMarkerPath(): ?string
    {
        $buildDir = rtrim(Str::replaceLast('.vite', '', Str::replaceLast($this->manifestFilename, '', $this->manifestPath)), '/');

        $path = "{$this->theme->getPath()}/{$buildDir}/" . self::DEV_SERVER_MARKER;

        if (File::isLocalPath($path, true)) {
            return $path;
        }

        if ($this->theme->hasParentTheme()) {
            $path = str_replace($this->theme->getPath(), $this->theme->getParentTheme()->getPath(), $path);
            if (File::isLocalPath($path, true)) {
                return $path;
            }
        }

        return null;
    }

    /**
     * Make sure the input is in the expected format.
     * @param $asset
     * @return array
     */
    private function normalizeAssetInput($asset): array
    {
        if (!is_array($asset)) {
            $asset = ['path' => $asset];
        }

        if (!isset($asset['path'])) {
            throw new RuntimeException(sprintf('[OFFLINE.Vite] Missing path in asset input: %s', json_encode($asset)));
        }

        if (!isset($asset['ext'])) {
            if (Str::endsWith($asset['path'], self::EXT_JS)) {
                $asset['ext'] = self::TYPE_JS;
            } else {
                $asset['ext'] = self::TYPE_CSS;
            }
        }

        if (!in_array($asset['ext'], [self::TYPE_JS, self::TYPE_CSS], true)) {
            throw new RuntimeException(sprintf('[OFFLINE.Vite] Invalid asset extension: %s', $asset['ext']));
        }

        return $asset;
    }
}
