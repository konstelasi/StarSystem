const { h } = window.StarSystem.Vue;

export const Overview = {
    props: ['greeting'],
    setup: (props) => () => h('p', props.greeting),
};
