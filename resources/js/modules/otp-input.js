// resources/js/modules/otp-input.js
// Six single-digit boxes that behave like one field: digits only, auto-advance, Backspace and
// arrow navigation, paste distribution, one-time-code autofill, and one completion callback.
export function createOtpInput({ length = 6, label = 'Verification code', describedBy = '', onComplete = null,
    onChange = null } = {}
) {
    const element = document.createElement('div');
    element.className = 'akd-otp akd-otp--joined';
    element.setAttribute('role', 'group');
    element.setAttribute('aria-label', label);
    if (describedBy) element.setAttribute('aria-describedby', describedBy);

    let completed = false;

    const boxes = Array.from({ length }, (_, index) => {
        const box = document.createElement('input');
        box.type = 'text';
        box.className = 'akd-otp__box';
        box.inputMode = 'numeric';
        box.maxLength = 1;
        box.pattern = '[0-9]';
        box.autocomplete = index === 0 ? 'one-time-code' : 'off';
        box.setAttribute('aria-label', `Digit ${index + 1} of ${length}`);
        element.appendChild(box);
        return box;
    });

    const getValue = () => boxes.map((box) => box.value).join('');

    function emit() {
        const value = getValue();
        onChange?.(value);

        if (value.length === length) {
            if (!completed) {
                completed = true;
                onComplete?.(value); // fires once per completed entry
            }
        } else {
            completed = false;
        }
    }

    function distribute(start, digits) {
        digits.split('').slice(0, length - start).forEach((digit, offset) => {
            boxes[start + offset].value = digit;
        });

        const next = boxes.findIndex((box) => box.value === '');
        boxes[next === -1 ? length - 1 : next].focus();
        emit();
    }

    boxes.forEach((box, index) => {
        box.addEventListener('input', () => {
            const digits = box.value.replace(/\D/g, '');
            box.value = '';

            if (digits === '') {
                emit();
                return;
            }

            if (digits.length === 1) {
                box.value = digits;
                boxes[index + 1]?.focus();
                emit();
                return;
            }

            distribute(index, digits); // autofill or multi-character input
        });

        box.addEventListener('keydown', (event) => {
            if (event.ctrlKey || event.metaKey || event.altKey) return;

            if (event.key === 'Backspace') {
                event.preventDefault();

                if (box.value) {
                    box.value = '';
                } else if (index > 0) {
                    boxes[index - 1].value = '';
                    boxes[index - 1].focus();
                }

                emit();
            } else if (event.key === 'Delete') {
                event.preventDefault();
                box.value = '';
                emit();
            } else if (event.key === 'ArrowLeft') {
                event.preventDefault();
                boxes[index - 1]?.focus();
            } else if (event.key === 'ArrowRight') {
                event.preventDefault();
                boxes[index + 1]?.focus();
            } else if (event.key === 'Home') {
                event.preventDefault();
                boxes[0].focus();
            } else if (event.key === 'End') {
                event.preventDefault();
                boxes[length - 1].focus();
            } else if (event.key.length === 1 && !/\d/.test(event.key)) {
                event.preventDefault(); // reject non-numeric characters
            }
        });

        box.addEventListener('paste', (event) => {
            event.preventDefault();
            const digits = (event.clipboardData || window.clipboardData).getData('text').replace(/\D/g, '');
            if (digits) distribute(digits.length >= length ? 0 : index, digits);
        });

        box.addEventListener('focus', () => box.select());
    });

    return {
        element,
        getValue,
        focus: () => boxes[0].focus(),
        clear() {
            boxes.forEach((box) => { box.value = ''; });
            completed = false;
            onChange?.('');
        },
        setDisabled(disabled) { boxes.forEach((box) => { box.disabled = disabled; }); },
        setInvalid(invalid) { boxes.forEach((box) => box.setAttribute('aria-invalid', String(invalid))); },
    };
}