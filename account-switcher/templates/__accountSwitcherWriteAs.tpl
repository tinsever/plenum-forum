{if $accounts|count}
	<div class="accountSwitcherWriteAs">
		<span id="accountSwitcherWriteAsLabel">{lang}wcf.accountSwitcher.writeAs{/lang}</span>
		<div class="dropdown" id="accountSwitcherWriteAs">
			<button type="button" class="button small dropdownToggle" aria-describedby="accountSwitcherWriteAsLabel">
				<span class="accountSwitcherWriteAs__account">
					{foreach from=$accounts item=account}
						{if $account->userID === $selectedUserID}
							{unsafe:$account->getAvatar()->getImageTag(24)}
							<span>{$account->username}</span>
						{/if}
					{/foreach}
				</span>
				{icon name='chevron-down' type='solid'}
			</button>
			<ul class="dropdownMenu">
				{foreach from=$accounts item=account}
					<li
						{if $account->userID === $selectedUserID}class="active"{/if}
						data-user-id="{$account->userID}"
						data-username="{$account->username}"
						data-link="{$account->getLink()}"
					>
						<span class="accountSwitcherWriteAs__account">
							{unsafe:$account->getAvatar()->getImageTag(24)}
							<span>{$account->username}</span>
						</span>
						<template>{unsafe:$account->getAvatar()->getImageTag(128)}</template>
					</li>
				{/foreach}
			</ul>
		</div>
		<input type="hidden" name="writeAsUserID" value="{$selectedUserID}" autocomplete="off">
	</div>

	<script data-relocate="true">
		require(["TinSever/AccountSwitcher/WriteAs"], ({ setup }) => {
			setup();
		});
	</script>
{/if}
