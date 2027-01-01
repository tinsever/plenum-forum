{include file='userMenuSidebar'}

{capture assign='contentHeaderNavigation'}
	{if $canLink}
		<li>
			{if $needsReauthentication}
				<a href="{$linkReauthenticationLink}" class="button buttonPrimary">
					{icon name='link'}
					<span>{lang}wcf.accountSwitcher.link{/lang}</span>
				</a>
			{else}
				<button type="button" class="button buttonPrimary accountSwitcherLinkButton" data-endpoint="{link controller='AccountSwitcherLinkDialog'}{/link}">
					{icon name='link'}
					<span>{lang}wcf.accountSwitcher.link{/lang}</span>
				</button>
			{/if}
		</li>
	{/if}
	{if $canCreate}
		<li>
			{if $needsReauthentication}
				<a href="{$createReauthenticationLink}" class="button">
					{icon name='user-plus'}
					<span>{lang}wcf.accountSwitcher.create{/lang}</span>
				</a>
			{else}
				<button type="button" class="button accountSwitcherCreateButton" data-endpoint="{link controller='AccountSwitcherCreateDialog'}{/link}">
					{icon name='user-plus'}
					<span>{lang}wcf.accountSwitcher.create{/lang}</span>
				</button>
			{/if}
		</li>
	{/if}
	{if $isAvailable && $accounts|count}
		<li>
			<button type="button" class="button accountSwitcherSortButton">
				{icon name='up-down'}
				<span>{lang}wcf.global.changeShowOrder{/lang}</span>
			</button>
		</li>
	{/if}
{/capture}

{include file='header' __sidebarLeftHasMenu=true}

<section class="section">
	<p>{lang}wcf.accountSwitcher.description{/lang}</p>
	{if !$isAvailable}
		<woltlab-core-notice type="warning">{lang}wcf.accountSwitcher.notAvailable{/lang}</woltlab-core-notice>
	{elseif $isLimitReached}
		<woltlab-core-notice type="info">{lang limit=ACCOUNT_SWITCHER_MAX_ACCOUNTS}wcf.accountSwitcher.link.error.limit{/lang}</woltlab-core-notice>
	{/if}
</section>

{if $accounts|count}
	<section class="section sectionContainerList">
		<ol class="containerList accountSwitcherList">
			{foreach from=$accounts item=account}
				{if $account->userID === $__wcf->user->userID}
					<li class="accountSwitcherList__item accountSwitcherList__item--active" data-user-id="{$account->userID}">
						{include file='__accountSwitcherListItem' isActive=true}
					</li>
				{else}
					<li class="accountSwitcherList__item" data-user-id="{$account->userID}">
						{include file='__accountSwitcherListItem' isActive=false}
					</li>
				{/if}
			{/foreach}
		</ol>
	</section>
{else}
	<woltlab-core-notice type="info">{lang}wcf.accountSwitcher.noAccounts{/lang}</woltlab-core-notice>
{/if}

<script data-relocate="true">
	require(["TinSever/AccountSwitcher/Page"], ({ setup }) => {
		{jsphrase name='wcf.global.changeShowOrder'}

		setup('{if !$needsReauthentication}{$openDialog}{/if}');
	});
</script>

{include file='footer'}
