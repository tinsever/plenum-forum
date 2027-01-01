<?php

namespace wcf\system\event\listener;

use forum\form\ThreadAddForm;
use wcf\data\user\User;
use wcf\system\exception\NamedUserException;
use wcf\system\form\builder\field\wysiwyg\WysiwygAttachmentFormField;
use wcf\system\form\builder\TemplateFormNode;
use wcf\system\user\WriteAsHandler;
use wcf\system\WCF;
use wcf\util\HtmlString;

/**
 * Starts a thread in the forum with the selected account.
 *
 * @license GNU Lesser General Public License <http://opensource.org/licenses/lgpl-license.php>
 */
final class AccountSwitcherThreadAddFormListener implements IParameterizedEventListener
{
    private ?TemplateFormNode $node = null;

    private int $selectedUserID = 0;

    #[\Override]
    public function execute($eventObj, $className, $eventName, array &$parameters)
    {
        \assert($eventObj instanceof ThreadAddForm);

        switch ($eventName) {
            case 'readParameters':
                $this->start();
                break;

            case 'createForm':
                // The form is built again after saving, a node cannot be added twice.
                $this->node = TemplateFormNode::create('accountSwitcherWriteAs')
                    ->templateName('__accountSwitcherWriteAs');
                $eventObj->form->appendChild($this->node);
                break;

            case 'save':
                $field = $eventObj->form->getNodeById('messageAttachments');
                if ($field instanceof WysiwygAttachmentFormField) {
                    WriteAsHandler::getInstance()->transferAttachments(
                        $field->getAttachmentHandler()?->getTmpHashes() ?? []
                    );
                }
                break;

            case 'readData':
                // Only reached if the form is shown, either for the first time or with errors.
                WriteAsHandler::getInstance()->stop();
                $board = $eventObj->board;
                $this->node?->variables([
                    'accounts' => WriteAsHandler::getInstance()->getAccounts(
                        static fn(User $user) => $board === null || $board->canStartThread($user)
                    ),
                    'selectedUserID' => $this->selectedUserID ?: WCF::getUser()->userID,
                ]);
                break;
        }
    }

    private function start(): void
    {
        $this->selectedUserID = \intval($_POST[WriteAsHandler::PARAMETER_NAME] ?? 0);
        if (!$this->selectedUserID) {
            return;
        }

        $error = WriteAsHandler::getInstance()->start($this->selectedUserID);
        if ($error !== null) {
            throw new NamedUserException(HtmlString::fromSafeHtml(
                WCF::getLanguage()->getDynamicVariable('wcf.accountSwitcher.switch.error.' . $error)
            ));
        }
    }
}
