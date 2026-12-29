document.addEventListener('DOMContentLoaded', function () {
    const previewBtn = document.getElementById('stripe-preview-button');
    if (previewBtn) {
        previewBtn.addEventListener('click', function (e) {
            e.preventDefault();
        })
    }

    // const stripeButtonContainer = document.getElementById('stripe-button-container');

    const btnStyleInputs = {
        textInput: document.getElementById('wp-ppdg-stripe_btn_text'),
        shapeInput: document.getElementById('wp-ppdg-stripe_btn_shape'),
        heightInput: document.getElementById('wp-ppdg-stripe_btn_height'),
        widthInput: document.getElementById('wp-ppdg-stripe_btn_width'),
        colorInput: document.getElementById('wp-ppdg-stripe_btn_color'),
    }

    wpec_render_stripe_btn_preview(previewBtn, btnStyleInputs);

    Object.values(btnStyleInputs).forEach((input) => {
        input.addEventListener('change', function (e) {
            wpec_render_stripe_btn_preview(previewBtn, btnStyleInputs)
        })
    })

    function wpec_render_stripe_btn_preview(previewBtn, btnStyleInputs) {
        previewBtn.className = 'wpec-stripe-btn';
        const text = btnStyleInputs.textInput.value || 'Stripe';
        const width = btnStyleInputs.widthInput.value + 'px' || 'auto';
        const colorClass = 'wpec-stripe-btn-color-' + String(btnStyleInputs.colorInput.value).toLowerCase();
        const sizeClass = 'wpec-stripe-btn-height-' + String(btnStyleInputs.heightInput.value).toLowerCase();

        previewBtn.innerText = text;
        previewBtn.style.width = width;
        previewBtn.classList.add(colorClass);
        previewBtn.classList.add(sizeClass);

        if (String(btnStyleInputs.shapeInput.value).toLowerCase() === 'pill') {
            previewBtn.classList.add('wpec-stripe-btn-pill');
        }
    }
})