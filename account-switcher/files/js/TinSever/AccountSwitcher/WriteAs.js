/**
 * Selects the account a reply or thread is written with.
 *
 * @license GNU Lesser General Public License <http://opensource.org/licenses/lgpl-license.php>
 */
define(["require", "exports", "tslib", "WoltLabSuite/Core/Ui/Dropdown/Simple"], function (require, exports, tslib_1, Simple_1) {
    "use strict";
    Object.defineProperty(exports, "__esModule", { value: true });
    exports.setup = setup;
    Simple_1 = tslib_1.__importDefault(Simple_1);

    /**
     * Shows the selected account next to the quick reply.
     */
    function updateSidebar(quickReply, item) {
        const sidebar = quickReply.querySelector(".messageSidebar");
        const username = sidebar?.querySelector(".username");
        if (!username) {
            return;
        }

        username.textContent = item.dataset.username;
        username.href = item.dataset.link;
        username.dataset.objectId = item.dataset.userId;

        const avatar = sidebar.querySelector(".userAvatar a, .userAvatar");
        if (avatar) {
            avatar.replaceChildren(item.querySelector("template").content.cloneNode(true));
            if (avatar.nodeName === "A") {
                avatar.href = item.dataset.link;
            }
        }
    }

    function setup() {
        const dropdown = document.getElementById("accountSwitcherWriteAs");
        const button = dropdown.querySelector(".dropdownToggle");
        const input = dropdown.parentElement.querySelector('input[name="writeAsUserID"]');
        const quickReply = dropdown.closest("#messageQuickReply");

        // The dropdown moves the menu to another place in the document.
        Simple_1.default.init(button);
        const items = Array.from(Simple_1.default.getDropdownMenu(dropdown.id).querySelectorAll("li"));

        items.forEach((item) => {
            item.addEventListener("click", () => {
                items.forEach((otherItem) => otherItem.classList.toggle("active", otherItem === item));
                button
                    .querySelector(".accountSwitcherWriteAs__account")
                    .replaceWith(item.querySelector(".accountSwitcherWriteAs__account").cloneNode(true));
                input.value = item.dataset.userId;

                if (quickReply) {
                    // The quick reply submits its data attributes, this one as `writeAsUserID`.
                    quickReply.dataset.writeAsUserId = item.dataset.userId;
                    updateSidebar(quickReply, item);
                }
            });
        });
    }
});
