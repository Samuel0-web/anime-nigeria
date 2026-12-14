import "../scss/admin.scss";
import "bootstrap-icons/font/bootstrap-icons.css";
import "@fortawesome/fontawesome-free/css/all.min.css";
import "@fontsource/atkinson-hyperlegible/400.css";
import "@fontsource/atkinson-hyperlegible/700.css";
import "@fontsource/jetbrains-mono/500.css";
import { initAccentColor } from "./modules/accent-color.js";
import { initPreloader } from "./modules/preloader";
import { initLogout } from "./modules/logout";
import { initAdminSidebar } from "./admin/sidebar";
import { initAdminNotifications } from "./admin/notifications";
import { initSystemConfig } from "./admin/system-config";
import { initMaintenanceConfig } from "./admin/maintenance-config";
import { initGoogleOAuthConfig } from "./admin/google-oauth-config";
import { initInlineStyles } from './modules/inline-style.js';

// Page-specific modules are dynamically imported below.
initAccentColor();
initPreloader();
initInlineStyles();

const pageModules = {
    profile: () =>
        import("./admin/profile").then(({ initAdminProfile }) =>
            initAdminProfile()
        ),

    announcements: () =>
        import("./admin/announcements").then(({ initAdminAnnouncements }) =>
            initAdminAnnouncements()
        ),

    "anaa-overview": () =>
        import("./admin/anaa-overview").then(({ initAnaaOverview }) =>
            initAnaaOverview()
        ),

    "anaa-setup": () =>
        import("./admin/anaa-setup").then(({ initAnaaSetup }) =>
            initAnaaSetup()
        ),

    "anaa-results": () =>
        import("./admin/anaa-results").then(({ initAnaaResults }) =>
            initAnaaResults()
        ),

    "anca-setup": () =>
        import("./admin/anca-setup").then(({ initAncaSetup }) =>
            initAncaSetup()
        ),

    blog: () =>
        import("./admin/blog").then(({ initAdminBlog }) =>
            initAdminBlog()
        ),

    help: () =>
        import("./admin/help").then(({ initAdminHelp }) =>
            initAdminHelp()
        ),

    "bug-reports": () =>
        import("./admin/bug-reports").then(({ initAdminBugReports }) =>
            initAdminBugReports()
        ),

    settings: () =>
        import("./member/settings.js").then(({ initSettingsPage }) =>
            initSettingsPage()
        ),

    "audit-logs": () =>
        import("./admin/audit-logs").then(({ initAuditLogs }) =>
            initAuditLogs()
        ),
};

document.addEventListener("DOMContentLoaded", async () => {
    // Global functionality
    initAdminSidebar({
        layoutId: "akdLayout",
        sidebarId: "akdSidebar",
        toggleBtnId: "sidebarToggle",
        closeBtnId: "sidebarClose",
        overlayId: "akdOverlay",
    });

    initAdminNotifications();
    initSystemConfig();
    initMaintenanceConfig();
    initGoogleOAuthConfig();
    initLogout();

    // Load only the module required by the current page.
    const pageKey = document.body.dataset.adminPage || "dashboard";
    const initializePage = pageModules[pageKey];

    if (initializePage) {
        try {
            await initializePage();
        } catch (error) {
            console.error(`Failed to initialize admin page module: ${pageKey}`, error);
        }
    }
});
