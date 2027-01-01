<?php

namespace wcf\action;

use Laminas\Diactoros\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use wcf\command\user\CreateRegistrationNotification;
use wcf\data\user\User;
use wcf\data\user\UserAction;
use wcf\event\user\RegistrationSpamChecking;
use wcf\system\event\EventHandler;
use wcf\system\exception\NamedUserException;
use wcf\system\exception\PermissionDeniedException;
use wcf\system\flood\FloodControl;
use wcf\system\form\builder\field\EmailFormField;
use wcf\system\form\builder\field\PasswordFormField;
use wcf\system\form\builder\field\user\UsernameFormField;
use wcf\system\form\builder\field\validation\FormFieldValidationError;
use wcf\system\form\builder\field\validation\FormFieldValidator;
use wcf\system\form\builder\Psr15DialogForm;
use wcf\system\user\group\assignment\UserGroupAssignmentHandler;
use wcf\system\user\LinkedAccountHandler;
use wcf\system\WCF;
use wcf\util\HtmlString;
use wcf\util\UserRegistrationUtil;
use wcf\util\UserUtil;

/**
 * Creates a new account and links it with the active user. The email address
 * does not need to be confirmed.
 *
 * @license GNU Lesser General Public License <http://opensource.org/licenses/lgpl-license.php>
 */
final class AccountSwitcherCreateDialogAction implements RequestHandlerInterface
{
    private const FLOOD_CONTROL_TYPE = 'com.tinsever.wcf.accountSwitcher.create';

    /**
     * Number of accounts that can be created from the same IP address per day.
     */
    private const DAILY_LIMIT = 10;

    /**
     * The dialog does not submit the verdict of the password strength meter.
     */
    private const PASSWORD_MIN_LENGTH = 8;

    #[\Override]
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $handler = LinkedAccountHandler::getInstance();

        // A hijacked session must not be able to link an account of the attacker.
        if (!$handler->canCreateAccounts() || WCF::getSession()->needsReauthentication()) {
            throw new PermissionDeniedException();
        }

        if ($handler->isLimitReached(WCF::getUser()->userID)) {
            throw $this->getException('wcf.accountSwitcher.link.error.limit', [
                'limit' => ACCOUNT_SWITCHER_MAX_ACCOUNTS,
            ]);
        }

        // Count by IP address, new accounts could otherwise create further accounts.
        $created = FloodControl::getInstance()->countGuestContent(
            self::FLOOD_CONTROL_TYPE,
            UserUtil::getIpAddress(),
            new \DateInterval('P1D')
        );
        if ($created['count'] >= self::DAILY_LIMIT) {
            throw $this->getException('wcf.accountSwitcher.create.error.dailyLimit');
        }

        $form = $this->getForm();
        if ($request->getMethod() === 'GET') {
            return $form->toResponse();
        }

        $response = $form->validateRequest($request);
        if ($response !== null) {
            return $response;
        }

        $data = $form->getData()['data'];
        $user = $this->createUser($data['username'], $data['email'], $data['password']);

        return new JsonResponse([
            'result' => [
                'message' => WCF::getLanguage()->getDynamicVariable('wcf.accountSwitcher.create.success', [
                    'target' => $user,
                ]),
            ],
        ]);
    }

    private function createUser(string $username, string $email, #[\SensitiveParameter] string $password): User
    {
        $event = new RegistrationSpamChecking($username, $email, UserUtil::getIpAddress());
        EventHandler::getInstance()->fire($event);
        if ($event->hasMatches()) {
            throw $this->getException('wcf.user.register.error.blacklistMatches');
        }

        $activeUser = WCF::getUser();
        $data = [
            'username' => $username,
            'email' => $email,
            'password' => $password,
            'languageID' => $activeUser->languageID,
            'signatureEnableHtml' => 1,
        ];
        if (\LOG_IP_ADDRESS) {
            $data['registrationIpAddress'] = UserUtil::getIpAddress();
        }

        $user = (new UserAction([], 'create', [
            'data' => $data,
            'languageIDs' => $activeUser->getLanguageIDs(),
        ]))->executeAction()['returnValues'];
        \assert($user instanceof User);

        try {
            LinkedAccountHandler::getInstance()->link($activeUser, $user);
        } catch (\Throwable $e) {
            // Without the link the user would not know that the account exists.
            (new UserAction([$user], 'delete'))->executeAction();

            throw $e;
        }

        FloodControl::getInstance()->registerGuestContent(self::FLOOD_CONTROL_TYPE, UserUtil::getIpAddress());
        UserGroupAssignmentHandler::getInstance()->checkUsers([$user->userID]);
        (new CreateRegistrationNotification($user))();

        return $user;
    }

    private function getForm(): Psr15DialogForm
    {
        $form = new Psr15DialogForm(
            'accountSwitcherCreate',
            WCF::getLanguage()->get('wcf.accountSwitcher.create')
        );
        $usernameField = UsernameFormField::create();
        $emailField = EmailFormField::create('email');
        $form->appendChildren([
            $usernameField
                ->required()
                ->autoFocus()
                ->autocomplete('off')
                ->minimumLength(\REGISTER_USERNAME_MIN_LENGTH)
                ->maximumLength(\REGISTER_USERNAME_MAX_LENGTH)
                ->addValidator(new FormFieldValidator('registration', static function (UsernameFormField $field) {
                    if ($field->getValidationErrors() === [] && !UserRegistrationUtil::isValidUsername($field->getValue())) {
                        $field->addValidationError(new FormFieldValidationError(
                            'invalid',
                            'wcf.form.field.username.error.invalid'
                        ));
                    }
                })),
            $emailField
                ->label('wcf.user.email')
                ->required()
                ->autocomplete('off')
                ->addValidator(new FormFieldValidator('registration', static function (EmailFormField $field) {
                    if ($field->getValidationErrors() !== []) {
                        return;
                    }

                    if (!UserRegistrationUtil::isValidEmail($field->getValue())) {
                        $field->addValidationError(new FormFieldValidationError(
                            'invalid',
                            'wcf.user.email.error.invalid'
                        ));
                    } elseif (User::getUserByEmail($field->getValue())->userID) {
                        $field->addValidationError(new FormFieldValidationError(
                            'notUnique',
                            'wcf.user.email.error.notUnique'
                        ));
                    }
                })),
            PasswordFormField::create('password')
                ->label('wcf.user.password')
                ->required()
                ->removeFieldClass('medium')
                ->addFieldClass('long')
                ->autocomplete('new-password')
                ->minimumLength(self::PASSWORD_MIN_LENGTH)
                ->fieldAttribute('passwordrules', UserRegistrationUtil::getPasswordRulesAttributeValue())
                ->addMeterRelatedField($usernameField)
                ->addMeterRelatedField($emailField),
        ]);
        $form->markRequiredFields(false);
        $form->build();

        return $form;
    }

    /**
     * @param array<string, mixed> $variables
     */
    private function getException(string $phrase, array $variables = []): NamedUserException
    {
        return new NamedUserException(HtmlString::fromSafeHtml(
            WCF::getLanguage()->getDynamicVariable($phrase, $variables)
        ));
    }
}
