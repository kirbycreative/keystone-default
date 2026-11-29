import elements from "./vendor/keystone/admin/build/elements.mjs";
import { defineConfig } from "vite";
import laravel, { refreshPaths } from "laravel-vite-plugin";
import path from "node:path";
import { spawn, spawnSync } from "node:child_process";

function juiceStyleWatcher() {
    const watcherPath = path.resolve("vendor/keystone/admin/resources/js/juice/styles/watch/watch.js");
    const viewPaths = [
        path.resolve("resources/views"),
        path.resolve("vendor/keystone/admin/resources/views")
    ];
    const outputPath = path.resolve("resources/css/system/auto.compiled.css");

    return {
        name: "juice-style-watcher",
        buildStart() {
            const result = spawnSync(process.execPath, [watcherPath, ...viewPaths, outputPath, "--once"], {
                stdio: "inherit"
            });

            if (result.status !== 0) {
                throw new Error("Juice style generation failed.");
            }
        },
        configureServer(server) {
            const watcher = spawn(process.execPath, [watcherPath, ...viewPaths, outputPath], {
                stdio: "inherit"
            });

            watcher.on("error", (error) => {
                server.config.logger.error(`Juice style watcher failed to start: ${error.message}`);
            });

            server.httpServer?.once("close", () => {
                if (!watcher.killed) watcher.kill("SIGTERM");
            });
        }
    };
}

export default defineConfig({
    root: ".",
    resolve: {
        preserveSymlinks: true
    },
    plugins: [
        elements(),
        juiceStyleWatcher(),
        laravel({
            input: [
                "resources/css/elements.compiled.css",
                "resources/css/system/style-guide-variables.css",
                "vendor/keystone/admin/resources/css/system/style-guide-variables.css",
                "resources/css/system/auto.compiled.css",
                "resources/scss/sections.scss",
                "vendor/keystone/admin/resources/scss/site/base.scss",
                "vendor/keystone/admin/resources/scss/elements/horizontal-cards.css",
                "vendor/keystone/admin/resources/scss/admin/keystone.scss",
                "vendor/keystone/admin/resources/fonts/proxima-nova/fonts.css",
                "vendor/keystone/admin/resources/js/admin/keystone-admin.js",
                "resources/js/app.js",
            ],
            refresh: [...refreshPaths, "vendor/keystone/admin/resources/views/**"]
        })
    ],
    server: {
        port: 5174,
        strictPort: true,
        watch: {
            ignored: ["**/storage/framework/views/**"]
        }
    }
});
