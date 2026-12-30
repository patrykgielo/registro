/*
 * The inquiry form (<x-inquiry.form>): the product modal and the "Zapytaj o sprzęt" block.
 * Texts and the form token come from the component; the endpoint is the form's action.
 */
const FIELDS = ['name', 'email', 'phone', 'service_id', 'date_from', 'date_to', 'message'];
const HONEYPOT = 'contact_confirm_url';

const blank = () => Object.fromEntries([...FIELDS, HONEYPOT].map((field) => [field, '']));

export function inquiryForm({ prefix, form_token, messages }) {
    return {
        values: blank(),
        loading: false,
        success: false,
        error: '',
        errors: {},

        reset() {
            // A message on its way keeps the form as it is: reopening the modal must not allow a
            // second send, nor let the late answer land on an emptied form.
            if (this.loading) {
                return;
            }

            this.values = blank();
            this.success = false;
            this.error = '';
            this.errors = {};
        },

        sendAnother() {
            this.reset();
            this.focusLater(() => document.getElementById(prefix + 'name'));
        },

        // x-show reveals an element on a timeout of its own, so focusing has to queue behind it
        focusLater(element) {
            this.$nextTick(() => setTimeout(() => element()?.focus(), 0));
        },

        showErrors(errors) {
            this.errors = Object.fromEntries(Object.entries(errors).map(([field, list]) => [field, list[0]]));

            const first = FIELDS.find((field) => this.errors[field] && document.getElementById(prefix + field));

            // An error without a field on screen (token, a hidden select) is shown as the message itself
            this.error = this.errors.form_token ?? (first ? messages.checkFields : Object.values(this.errors)[0]);

            if (first) {
                this.focusLater(() => document.getElementById(prefix + first));
            }
        },

        submit() {
            if (this.loading) {
                return;
            }

            this.loading = true;
            this.error = '';
            this.errors = {};

            fetch(this.$refs.form.getAttribute('action'), {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    Accept: 'application/json',
                    'X-CSRF-TOKEN': document.querySelector('meta[name=csrf-token]').content,
                },
                body: JSON.stringify({ ...this.values, form_token }),
            })
                .then(async (response) => {
                    const body = await response.json().catch(() => ({}));

                    if (response.ok && body.success) {
                        this.success = true;
                        this.focusLater(() => this.$refs.success);
                    } else if (response.status === 422 && body.errors) {
                        this.showErrors(body.errors);
                    } else if (response.status === 429 && body.message) {
                        this.error = body.message;
                    } else if (response.status === 419) {
                        this.error = messages.reload;
                    } else {
                        this.error = messages.generic;
                    }
                })
                .catch(() => {
                    this.error = messages.network;
                })
                .finally(() => {
                    this.loading = false;
                });
        },
    };
}
