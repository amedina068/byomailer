/**
 * One plain help line for each item of the main menu, by the key of the item.
 * The menu shows the line as a tooltip.
 */
export const navigationDescriptions: Record<string, string> = {
    dashboard: 'A summary of your sending, your contacts and your SES setup.',
    reputation:
        'Your bounce and complaint rates. If the rates are too high, Amazon SES can stop your sending.',
    lists: 'Groups of contacts. A contact can be in more than one list.',
    contacts: 'The people that you send email to.',
    tags: 'Labels that you put on contacts to sort them.',
    segments: 'Saved filters that select a group of contacts.',
    attributes:
        'Custom fields on each contact, for example a plan or a country.',
    newsletters: 'Emails that you send one time to a group of contacts.',
    sequences:
        'A series of emails that each contact gets in order, with a delay between the emails.',
    automations:
        'Rules that do one action when a contact gets a tag, joins a list, finishes a sequence or gets a new attribute value.',
    'visual-automations':
        'Automations that you draw as a flow, with steps, delays and branches.',
    projects:
        'Folders that keep the newsletters, sequences and automations of one goal together.',
    blocks: 'Parts of email content that you can use again in many emails.',
    'email-templates': 'Layouts that give your emails the same design.',
    'email-logs': 'A record of each request to SES and each delivery event.',
    admin: 'Manage the users of this BYOMailer instance.',
};
