import { mount } from '@vue/test-utils';
import { describe, expect, it } from 'vitest';

import InputError from '@/components/InputError.vue';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { fieldErrorAttrs, fieldErrorId } from '@/lib/fieldErrors';

describe('fieldErrorAttrs', () => {
    it('links a field to its error when the field has an error', () => {
        expect(fieldErrorAttrs('email', 'The email is not valid.')).toEqual({
            'aria-invalid': 'true',
            'aria-describedby': 'email-error',
        });
    });

    it('adds nothing when the field has no error', () => {
        expect(fieldErrorAttrs('email', undefined)).toEqual({});
        expect(fieldErrorAttrs('email', '')).toEqual({});
    });

    it('builds the error id from the field id', () => {
        expect(fieldErrorId('token-name')).toBe('token-name-error');
    });
});

describe('InputError', () => {
    it('announces the message and gives it the id of the field error', () => {
        const wrapper = mount(InputError, {
            props: { field: 'email', message: 'Required.' },
        });

        const message = wrapper.get('#email-error');
        expect(message.attributes('role')).toBe('alert');
        expect(message.text()).toBe('Required.');
    });

    it('keeps the alert role when no field id is given', () => {
        const wrapper = mount(InputError, { props: { message: 'Required.' } });

        expect(wrapper.get('[role="alert"]').text()).toBe('Required.');
    });

    it('stays hidden when there is no message', () => {
        const wrapper = mount(InputError, { props: { field: 'email' } });

        expect(wrapper.attributes('style')).toContain('display: none');
    });
});

describe('Input', () => {
    it('marks itself invalid and points to its error', () => {
        const input = mount(Input, {
            props: { error: 'Required.' },
            attrs: { id: 'email' },
        }).get('input');

        expect(input.attributes('aria-invalid')).toBe('true');
        expect(input.attributes('aria-describedby')).toBe('email-error');
    });

    it('has no error attributes when the field is valid', () => {
        const input = mount(Input, { attrs: { id: 'email' } }).get('input');

        expect(input.attributes('aria-invalid')).toBeUndefined();
        expect(input.attributes('aria-describedby')).toBeUndefined();
    });
});

describe('Label', () => {
    it('shows a required marker that screen readers skip', () => {
        const wrapper = mount(Label, {
            props: { for: 'name', required: true },
            slots: { default: 'Token name' },
        });

        const marker = wrapper.get('[data-slot="required-marker"]');
        expect(marker.text()).toBe('*');
        expect(marker.attributes('aria-hidden')).toBe('true');
        expect(wrapper.attributes('required')).toBeUndefined();
    });

    it('shows no marker on an optional field', () => {
        const wrapper = mount(Label, { slots: { default: 'Name' } });

        expect(wrapper.find('[data-slot="required-marker"]').exists()).toBe(
            false,
        );
    });
});
