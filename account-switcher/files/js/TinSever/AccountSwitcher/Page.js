/**
 * Buttons of the page that lists the linked accounts.
 *
 * @license GNU Lesser General Public License <http://opensource.org/licenses/lgpl-license.php>
 */
define(["require", "exports", "WoltLabSuite/Core/Ajax/Backend", "WoltLabSuite/Core/Component/ChangeShowOrder", "WoltLabSuite/Core/Component/Confirmation", "WoltLabSuite/Core/Component/Dialog", "WoltLabSuite/Core/Dom/Change/Listener", "WoltLabSuite/Core/Ui/Notification", "WoltLabSuite/Core/Ui/User/Search/Input"], function (require, exports, Backend_1, ChangeShowOrder_1, Confirmation_1, Dialog_1, Listener_1, Notification_1, Input_1) {
    "use strict";
    Object.defineProperty(exports, "__esModule", { value: true });
    exports.setup = setup;

    /**
     * Calls the function whenever the element of the dialog is added to the page.
     * The dialog replaces its content if the form has errors.
     */
    function whenAdded(id, callback) {
        let knownElement = null;
        const observer = new MutationObserver(() => {
            const element = document.getElementById(id);
            if (element !== null && element !== knownElement) {
                knownElement = element;
                callback(element);
            }
        });
        observer.observe(document.body, { childList: true, subtree: true });

        return observer;
    }

    async function openLinkDialog(button) {
        // Suggest usernames while typing, skipping the accounts that are already linked.
        const observer = whenAdded("accountSwitcherLink_username", (input) => {
            const excludedSearchValues = Array.from(document.querySelectorAll(".accountSwitcherList .username")).map((username) => username.textContent.trim());
            new Input_1(input, { excludedSearchValues });
        });
        try {
            await openDialog(button);
        }
        finally {
            observer.disconnect();
        }
    }

    async function openCreateDialog(button) {
        // Dialogs do not set up password inputs, the strength meter fails without it.
        const observer = whenAdded("accountSwitcherCreate_password", () => Listener_1.trigger());
        try {
            await openDialog(button);
        }
        finally {
            observer.disconnect();
        }
    }

    async function openDialog(button) {
        const { ok, result } = await (0, Dialog_1.dialogFactory)().usingFormBuilder().fromEndpoint(button.dataset.endpoint);
        if (!ok) {
            return;
        }

        if (result?.redirectUrl) {
            window.location.href = result.redirectUrl;
            return;
        }

        (0, Notification_1.show)(result?.message, () => window.location.reload());
    }

    async function switchTo(button) {
        button.disabled = true;
        try {
            const response = await (0, Backend_1.prepareRequest)(`${window.WSC_RPC_API_URL}account-switcher/accounts/${button.dataset.userId}/switch`)
                .post({ returnUrl: window.location.href.split("#")[0] })
                .fetchAsJson();

            window.location.assign(response.redirectUrl ?? window.location.href.split("#")[0]);
        }
        finally {
            button.disabled = false;
        }
    }

    async function setMainAccount(button) {
        button.disabled = true;
        try {
            await (0, Backend_1.prepareRequest)(`${window.WSC_RPC_API_URL}account-switcher/accounts/${button.dataset.userId}/main`)
                .post()
                .fetchAsJson();

            window.location.reload();
        }
        finally {
            button.disabled = false;
        }
    }

    async function unlink(button) {
        const confirmed = await (0, Confirmation_1.confirmationFactory)().custom(button.dataset.confirmMessage).withoutMessage();
        if (!confirmed) {
            return;
        }

        await (0, Backend_1.prepareRequest)(`${window.WSC_RPC_API_URL}account-switcher/accounts/${button.dataset.userId}/unlink`)
            .post()
            .fetchAsJson();

        (0, Notification_1.show)(undefined, () => window.location.reload());
    }

    function setup(initialDialog) {
        const linkButton = document.querySelector(".accountSwitcherLinkButton");
        linkButton?.addEventListener("click", () => void openLinkDialog(linkButton));
        const createButton = document.querySelector(".accountSwitcherCreateButton");
        createButton?.addEventListener("click", () => void openCreateDialog(createButton));
        const sortButton = document.querySelector(".accountSwitcherSortButton");
        if (sortButton) {
            (0, ChangeShowOrder_1.setup)(sortButton, "account-switcher/accounts/show-order");
        }

        document.querySelectorAll(".accountSwitcherSwitchButton").forEach((button) => {
            button.addEventListener("click", () => void switchTo(button));
        });
        document.querySelectorAll(".accountSwitcherMainButton").forEach((button) => {
            button.addEventListener("click", () => void setMainAccount(button));
        });
        document.querySelectorAll(".accountSwitcherUnlinkButton").forEach((button) => {
            button.addEventListener("click", () => void unlink(button));
        });

        const initialButton = { link: linkButton, create: createButton }[initialDialog];
        if (initialButton) {
            // Drop the parameter, so that a reload does not open the dialog again.
            window.history.replaceState(null, "", window.location.href.replace(/[?&](?:link|create)=1(?=&|#|$)/, ""));

            initialButton.click();
        }
    }
});
