/* global wpecStripeData */

function wpec_check_stripe_webhooks() {
	const url = new URL(wpecStripeData.ajaxUrl);
	url.searchParams.append('action', 'wpec_check_stripe_webhooks');
	url.searchParams.append('nonce', wpecStripeData.nonce_check_stripe_webhook);

	fetch(url)
		.then(response => response.json())
		.then(res => {
			if (res.success) {
				const data = res.data;
				try {
					document.querySelector('span.wpec-live-stripe-webhook-status').innerHTML = `<span class="dashicons dashicons-${data.live.status}"></span> ${data.live.msg}`;
					document.querySelector('span.wpec-test-stripe-webhook-status').innerHTML = `<span class="dashicons dashicons-${data.test.status}"></span> ${data.test.msg}`;

					const liveBtn = document.querySelector('button.wpec-create-stripe-webhook-btn[data-hook-mode="live"]');
					const testBtn = document.querySelector('button.wpec-create-stripe-webhook-btn[data-hook-mode="test"]');

					if (data.live.hidebtn) {
						liveBtn.style.display = 'none';
					} else {
						liveBtn.style.display = '';
					}

					if (data.test.hidebtn) {
						testBtn.style.display = 'none';
					} else {
						testBtn.style.display = '';
					}

				} catch (e) {
					alert(e);
				}
			} else {
				alert(res.data.message);
			}
		})
		.catch(err => {
			console.error(err);
		});
}

function wpec_create_stripe_webhook(e){
	e.preventDefault();

	const button = this;

	const hookMode = button.getAttribute('data-hook-mode');
	const createBtn = button;
	createBtn.disabled = true;

	const statusSpan = document.querySelector(`span.wpec-${hookMode}-stripe-webhook-status`);
	statusSpan.innerHTML = `<span class="dashicons dashicons-update"></span> ${wpecStripeData.str.creatingWebhook}`;

	const payload = new URLSearchParams({
		action: 'wpec_create_stripe_webhook',
		mode: hookMode,
		nonce: wpecStripeData.nonce_create_stripe_webhook,
	});

	fetch(wpecStripeData.ajaxUrl, {
		method: 'POST',
		headers: {
			'Content-Type': 'application/x-www-form-urlencoded',
		},
		body: payload
	})
	.then(response => response.json())
	.then(res => {

		if (res) {
			try {
				statusSpan.innerHTML = `<span class="dashicons dashicons-${res.status}"></span> ${res.msg}`;

				if (res.hidebtn) {
					createBtn.style.display = 'none';
				} else {
					createBtn.style.display = '';
				}
			} catch (err) {
				alert(err);
				return false;
			}
		}
		return true;
	})
	.catch(error => {
		console.error(error);
	})
	.finally(() => {
		createBtn.disabled = false;
	});
}

function wpec_delete_stripe_webhooks(e){
	e.preventDefault();

	const deleteBtn = e.currentTarget;
	deleteBtn.disabled = true;

	const prevHtml = deleteBtn.innerHTML;
	deleteBtn.innerHTML = wpecStripeData.str.deleting;

	const payload = new URLSearchParams({
		action: 'wpec_delete_stripe_webhooks',
		nonce: wpecStripeData.nonce_delete_stripe_webhook
	});

	fetch(wpecStripeData.ajaxUrl, {
		method: 'POST',
		headers: {
			'Content-Type': 'application/x-www-form-urlencoded',
		},
		body: payload
	})
		.then(response => response.json())
		.then(res => {

			wpec_check_stripe_webhooks();
			alert(res.data.message);

		})
		.catch(error => {
			console.error(error);
		})
		.finally(() => {
			deleteBtn.disabled = false;
			deleteBtn.innerHTML = prevHtml;
		});
}

document.addEventListener('DOMContentLoaded', function(){
	wpec_check_stripe_webhooks();

	const webhookCreateBtns = document.querySelectorAll('button.wpec-create-stripe-webhook-btn')
	webhookCreateBtns?.forEach(button => {
		button.addEventListener('click', wpec_create_stripe_webhook);
	});

	const webhookDelBtn = document.getElementById('wpec-delete-stripe-webhooks-btn');
	webhookDelBtn?.addEventListener('click', wpec_delete_stripe_webhooks);
})
