import React, {useEffect, useLayoutEffect, useState} from 'react';
import {createRoot} from 'react-dom/client';
import {Button, Card, ConfigProvider, Dropdown, Segmented, Select, Space} from 'antd';
import zhCN from 'antd/locale/zh_CN';
import {ProLayout} from '@ant-design/pro-layout';
import {
    ApartmentOutlined, ArrowDownOutlined, ArrowRightOutlined, ArrowUpOutlined, BankOutlined,
    BarChartOutlined, CustomerServiceOutlined, FileTextOutlined, GiftOutlined, GlobalOutlined,
    LogoutOutlined, SettingOutlined, ShoppingOutlined, TeamOutlined, UserAddOutlined, UserOutlined,
} from '@ant-design/icons';

const icons = [BarChartOutlined, TeamOutlined, ShoppingOutlined, GlobalOutlined, GiftOutlined,
    BankOutlined, FileTextOutlined, CustomerServiceOutlined, SettingOutlined];
const labels = ['数据概览', '会员管理', '出租管理', '推广管理', '活动管理', '资金管理', '内容管理', '客服管理', '系统管理'];
const tokens = {
    colorPrimary: '#1677ff',
    colorText: '#18233a',
    colorTextSecondary: '#58677f',
    fontFamily: '"Microsoft YaHei", "PingFang SC", system-ui, sans-serif',
    borderRadius: 9,
    colorBgLayout: '#f3f6fb',
};

function navigate(item) {
    if (item.newTab) window.open(item.url, '_blank', 'noopener,noreferrer');
    else {
        const url = new URL(item.url, location.href);
        if (window.Livewire?.navigate && url.origin === location.origin
            && (url.pathname === '/admin' || url.pathname.startsWith('/admin/'))) {
            if (url.href !== location.href) window.Livewire.navigate(url.href);
        } else window.location.assign(item.url);
    }
}

function Shell({data}) {
    const [collapsed, setCollapsed] = useState(() => matchMedia('(max-width: 767px)').matches);
    const [mobile, setMobile] = useState(() => matchMedia('(max-width: 767px)').matches);
    const [search, setSearch] = useState(false);
    const activeGroupIndex = data.groups.findIndex(group => group.active && group.label !== '数据概览');
    const activeGroupKey = activeGroupIndex >= 0 ? 'group-' + activeGroupIndex : null;
    const [openKeys, setOpenKeys] = useState(() => activeGroupKey ? [activeGroupKey] : []);
    const selected = data.groups.flatMap(group => group.items).find(item => item.active);
    const headerActions = [
        <Select key="search" className="admin-pro-search" aria-label="搜索菜单" placeholder="搜索菜单"
            value={null} open={search} showSearch optionFilterProp="label" onOpenChange={setSearch}
            options={data.groups.flatMap(group => group.items.map(item => ({label: item.label, value: item.url, item})))}
            onSelect={(_, option) => { setSearch(false); navigate(option.item); }} />,
        <Dropdown key="account" trigger={['click']} menu={{items: [
            {key: 'security', label: <a href={data.security}>账号安全</a>, icon: <SettingOutlined/>},
            {key: 'logout', label: '退出登录', icon: <LogoutOutlined/>},
        ], onClick: ({key}) => {
            if (key === 'logout') document.getElementById('admin-pro-logout').requestSubmit();
        }}}>
            <Button type="text" aria-label="账号菜单" icon={<UserOutlined/>}><span className="admin-pro-user">{data.name}</span></Button>
        </Dropdown>,
    ];
    const routes = data.groups.map((group, index) => {
        const Icon = icons[labels.indexOf(group.label)] || SettingOutlined;
        if (group.label === '数据概览' && group.items.length === 1) {
            const [link] = group.items;
            return {key: link.url, path: link.url, name: link.label, icon: <Icon/>, link};
        }
        return {key: 'group-' + index, path: '/group-' + index, name: group.label, icon: <Icon/>,
            children: group.items.map(link => ({key: link.url, path: link.url, name: link.label, link}))};
    });

    useEffect(() => {
        const viewport = matchMedia('(max-width: 767px)');
        const onResize = () => setMobile(viewport.matches);
        viewport.addEventListener('change', onResize);
        return () => viewport.removeEventListener('change', onResize);
    }, []);

    useEffect(() => {
        if (activeGroupKey) setOpenKeys(keys => keys.includes(activeGroupKey) ? keys : [...keys, activeGroupKey]);
    }, [activeGroupKey]);

    useLayoutEffect(() => {
        document.getElementById('admin-pro-layout')?.toggleAttribute('data-compact', collapsed && !mobile);
    }, [collapsed, mobile]);

    return <>
        <form hidden id="admin-pro-logout" method="post" action={data.logout}>
            <input name="_token" type="hidden" value={data.csrf}/>
        </form>
        <ProLayout title="租赁运营后台" logo={<div className="admin-pro-logo"><ApartmentOutlined/></div>}
            route={{routes}} location={{pathname: selected?.url || location.href}}
            layout="mix" navTheme="light" fixedHeader fixSiderbar siderWidth={212}
            collapsed={collapsed} onCollapse={setCollapsed} disableMobile={false}
            onMenuHeaderClick={() => navigate({url: data.home})}
            menuProps={{openKeys: collapsed && !mobile ? undefined : openKeys,
                onOpenChange: setOpenKeys, selectedKeys: selected ? [selected.url] : []}}
            token={{header: {colorBgHeader: '#fff'}, sider: {colorMenuBackground: '#fff',
                colorBgMenuItemSelected: '#e7f1ff', colorTextMenuSelected: '#0958d9', colorTextMenu: '#374862'}}}
            actionsRender={() => headerActions}
            menuItemRender={(item, element) => item.link ? <a href={item.link.url}
                data-ops-navigate={item.link.newTab ? undefined : ''}
                aria-current={item.link.active ? 'page' : undefined}
                target={item.link.newTab ? '_blank' : undefined}
                rel={item.link.newTab ? 'noopener noreferrer' : undefined}>{element}</a> : element}
        />
    </>;
}

const metrics = [
    ['registrations', '注册会员', '人', UserAddOutlined], ['rentals', '出租订单', '笔', ApartmentOutlined],
    ['purchases', '购买订单', '笔', ShoppingOutlined], ['deposits', '充值到账', '', ArrowDownOutlined],
    ['withdrawals', '提现出款', '', ArrowUpOutlined],
];
const number = new Intl.NumberFormat('zh-CN');
const money = new Intl.NumberFormat('zh-CN', { minimumFractionDigits: 2, maximumFractionDigits: 2 });

function Trend({days}) {
    const labels = ['注册', '出租', '购买'];
    const colors = ['#1677ff', '#55a89b', '#ad8af3'];
    const [selected, setSelected] = useState(null);
    const maximum = Math.max(3, ...days.flatMap(day => day.values));
    const step = Math.ceil(maximum / 3);
    return <Card title="近 7 日业务趋势">
        <div className="admin-pro-chart-legend">{labels.map((label, index) =>
            <span key={label}><i style={{background: colors[index]}}/>{label}</span>)}</div>
        <div className="admin-pro-chart">
            <div className="admin-pro-axis" aria-hidden="true">{[3,2,1,0].map(n => <span key={n}>{n * step}</span>)}</div>
            <div className="admin-pro-plot">{days.map(({day, values}) => {
                const description = labels.map((label, index) => label + ' ' + values[index]).join('，');
                return <button type="button" key={day} aria-label={day+'，'+description}
                    aria-pressed={selected === day} onClick={() => setSelected(day)} title={description}>
                    <span className="admin-pro-bars">{values.map((value,index) => <i key={labels[index]}
                        style={{height: value/(step*3)*100+'%',background:colors[index]}}/>)}</span>
                    <span className="admin-pro-axis-label">{day}</span>
                </button>;
            })}</div>
        </div>
        {selected && <div role="status" className="admin-pro-chart-selection">{selected} · {labels.map((label,i) =>
            label+' '+days.find(day => day.day === selected).values[i]).join(' · ')}</div>}
    </Card>;
}

function Dashboard({data}) {
    const [period, setPeriod] = useState('today');
    useEffect(() => { document.getElementById('admin-pro-dashboard').classList.add('admin-pro-dashboard-mounted'); }, []);
    return <>
        <div className="admin-pro-summary-heading">
            <span>统计时间 <time dateTime={data.date}>{data.date}</time> · UTC+8</span>
            <Segmented aria-label="统计时段" options={[{label:'今日',value:'today'},
                {label:'昨日',value:'yesterday'},{label:'累计',value:'total'}]} value={period} onChange={setPeriod}/>
        </div>
        <div className="admin-pro-metrics" style={{'--metric-count': metrics.filter(([key]) => data.summary[key]).length}}>
            {metrics.filter(([key]) => data.summary[key]).map(([key,label,unit,Icon]) => {
                const stat = data.summary[key];
                const amounts = unit ? [[unit, stat[period]]] : Object.entries(stat[period]);
                return <Card className="admin-pro-metric" key={key} size="small">
                    <div className="admin-pro-metric-label"><span><Icon/></span>{label}</div>
                    <div className="admin-pro-amounts">
                        {amounts.length ? amounts.map(([name, amount]) => <div key={name}>
                            {unit ? number.format(amount) : money.format(amount / 100)} <small>{name}</small>
                        </div>) : <span>—</span>}
                    </div>
                    {unit && period === 'today' && <div className="admin-pro-metric-history">昨日 {number.format(stat.yesterday)} {unit}</div>}
                </Card>;
            })}
        </div>
        <div className={'admin-pro-dashboard-grid' + ((data.tasks.length || data.links.length) ? ' admin-pro-dashboard-with-tasks' : '')}>
            <Trend days={data.trend}/>
            {Boolean(data.tasks.length || data.links.length) && <aside className="admin-pro-dashboard-side" aria-label="运营入口">
                {Boolean(data.tasks.length) && <Card title="待审核">
                    {data.tasks.map(task => <a key={task.url} href={task.url} data-ops-navigate="" className="admin-pro-task">
                        <span>{task.label}</span><strong>{task.count} 笔 <ArrowRightOutlined/></strong>
                    </a>)}
                </Card>}
                {Boolean(data.links.length) && <Card title="常用入口" size="small">
                    <Space wrap>{data.links.map(link => <Button key={link.url} href={link.url} data-ops-navigate="">{link.label}</Button>)}</Space>
                </Card>}
            </aside>}
        </div>
    </>;
}

const roots = new Map();

function mount(id, Component, dataId = id) {
    const el = document.getElementById(id);
    const payload = document.getElementById(dataId);
    const previous = roots.get(id);
    if (previous && previous.element !== el) {
        previous.root.unmount();
        roots.delete(id);
    }
    if (!el || !payload) return;
    const data = JSON.parse(payload.dataset.layout);
    if (!roots.has(id)) roots.set(id, {element: el, root: createRoot(el)});
    roots.get(id).root.render(<ConfigProvider locale={zhCN} theme={{token:tokens, zIndexPopupBase: 38}}>
        <Component data={data}/>
    </ConfigProvider>);
}

function renderPage() {
    mount('admin-pro-layout', Shell, 'admin-pro-layout-data');
    mount('admin-pro-dashboard', Dashboard);
}

document.addEventListener('livewire:navigated', renderPage);
renderPage();
