{if $accounts|count}
	<ul class="accountSwitcher__list" role="list">
		{foreach from=$accounts item=account}
			{assign var='__unread' value=$unreadCounts[$account->userID]}
			<li class="accountSwitcher__item" data-user-id="{$account->userID}" data-username="{$account->username}">
				<button
					type="button"
					class="accountSwitcher__switch"
					{if $account->banned}disabled title="{lang}wcf.accountSwitcher.switch.error.banned{/lang}"{/if}
				>
					<span class="accountSwitcher__avatar">{unsafe:$account->getAvatar()->getImageTag(48)}</span>
					<span class="accountSwitcher__details">
						<span class="accountSwitcher__username">{$account->username}</span>
						<span class="accountSwitcher__badges">{include file='__accountSwitcherAccountBadges'}</span>
					</span>
				</button>
				<span class="accountSwitcher__meta">
					{if $__unread[notifications]}
						<button
							type="button"
							class="accountSwitcher__counter jsTooltip"
							data-open="notifications"
							title="{lang count=$__unread[notifications]}wcf.accountSwitcher.unreadNotifications{/lang}"
							{if $account->banned}disabled{/if}
						>
							{icon name='bell' type='solid'} {#$__unread[notifications]}
						</button>
					{/if}
					{if $__unread[conversations]}
						<button
							type="button"
							class="accountSwitcher__counter jsTooltip"
							data-open="conversations"
							title="{lang count=$__unread[conversations]}wcf.accountSwitcher.unreadConversations{/lang}"
							{if $account->banned}disabled{/if}
						>
							{icon name='comments' type='solid'} {#$__unread[conversations]}
						</button>
					{/if}
					{if $account->multifactorActive}
						<span class="accountSwitcher__multifactor jsTooltip" title="{lang}wcf.accountSwitcher.multifactorRequired{/lang}">
							{icon name='shield-halved' type='solid'}
						</span>
					{/if}
				</span>
			</li>
		{/foreach}
	</ul>
	<span class="userMenuContentStatus accountSwitcher__noResults" hidden>{lang}wcf.accountSwitcher.search.noResults{/lang}</span>
{else}
	<div class="userMenuContentStatus accountSwitcher__empty">
		<p>{lang}wcf.accountSwitcher.noAccounts{/lang}</p>
	</div>
{/if}
